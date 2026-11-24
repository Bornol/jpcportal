<?php

namespace App\Services\AI;

use App\Models\AiChatAttachment;
use App\Models\AiChatMessage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Stores JPC AIDE chat files on the private disk and records only safe
 * metadata in MySQL. Extraction failures never abort the upload: the file is
 * retained, marked honestly, and remains downloadable by its owner.
 */
class AiChatAttachmentService
{
    public function __construct(
        private readonly AiChatDocumentExtractor $extractor,
    ) {}

    /**
     * @param  array<int, UploadedFile>  $files
     * @param  array<int, string>  $links
     * @return array<int, AiChatAttachment>
     */
    public function attach(AiChatMessage $message, User $user, array $files = [], array $links = []): array
    {
        $created = [];

        foreach (array_values($links) as $url) {
            $created[] = $this->storeLink($message, $user, (string) $url);
        }

        foreach (array_values($files) as $index => $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $created[] = $this->storeFile($message, $user, $file, $index);
        }

        return $created;
    }

    /**
     * Strict server-side extension/MIME/size validation. The request layer
     * checks counts and basic file validity; this remains the source of truth
     * even if the service is called directly.
     */
    public function validateFile(UploadedFile $file, int $index = 0): void
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, (array) config('ai_chat_attachments.allowed_extensions', []), true)) {
            throw ValidationException::withMessages([
                "attachments.{$index}" => 'This file type is not allowed. Upload a PDF, Word, Excel, PowerPoint, text, CSV, or image file.',
            ]);
        }

        $maxKb = (int) config('ai_chat_attachments.max_file_size_kb', 20480);

        if ((int) $file->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages([
                "attachments.{$index}" => 'Each attachment must be '.$this->formatSize($maxKb * 1024).' or smaller.',
            ]);
        }

        $actualMime = strtolower((string) ($file->getMimeType() ?: $file->getClientMimeType()));
        $allowed = (array) config("ai_chat_attachments.allowed_mime_types.{$extension}", []);

        if ($actualMime === '' || ! in_array($actualMime, $allowed, true)) {
            throw ValidationException::withMessages([
                "attachments.{$index}" => 'The file content does not match its extension. Upload a genuine '.$extension.' file.',
            ]);
        }
    }

    private function storeFile(AiChatMessage $message, User $user, UploadedFile $file, int $index): AiChatAttachment
    {
        $this->validateFile($file, $index);

        $extension = strtolower($file->getClientOriginalExtension());
        $original = $this->sanitizeFilename($file->getClientOriginalName(), $extension);
        $stored = (string) Str::uuid().'.'.$extension;
        $disk = (string) config('ai_chat_attachments.disk', 'local');
        $directory = trim((string) config('ai_chat_attachments.directory', 'ai-assistant'), '/')
            .'/'.$user->id.'/'.$message->conversation_id;

        $path = $file->storeAs($directory, $stored, ['disk' => $disk]);

        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages([
                "attachments.{$index}" => 'The file could not be stored securely. Please try again.',
            ]);
        }

        $attachment = $message->attachments()->create([
            'original_filename' => $original,
            'stored_filename' => $stored,
            'mime_type' => strtolower((string) ($file->getMimeType() ?: $file->getClientMimeType())),
            'file_size' => (int) $file->getSize(),
            'storage_path' => $path,
            'processing_status' => 'processing',
            'uploaded_by' => $user->id,
        ]);

        try {
            $fullPath = Storage::disk($disk)->path($path);
            $result = $this->extractor->extract($fullPath, $extension, (string) $attachment->mime_type);

            $attachment->forceFill([
                'processing_status' => $result['status'],
                'extracted_text' => $result['text'],
                'processing_error' => $result['error'],
            ])->save();
        } catch (Throwable $e) {
            Log::warning('JPC AIDE attachment processing failed', [
                'attachment_id' => $attachment->id,
                'error' => $e->getMessage(),
            ]);

            $attachment->forceFill([
                'processing_status' => 'failed',
                'processing_error' => 'The file was saved but could not be processed.',
            ])->save();
        }

        return $attachment;
    }

    private function storeLink(AiChatMessage $message, User $user, string $url): AiChatAttachment
    {
        $url = trim($url);

        if (! $this->isSafeHttpUrl($url)) {
            throw ValidationException::withMessages([
                'links' => 'Enter a valid http:// or https:// link.',
            ]);
        }

        $host = (string) parse_url($url, PHP_URL_HOST);

        return $message->attachments()->create([
            'original_filename' => $host !== '' ? $host : Str::limit($url, 180),
            'mime_type' => 'text/uri-list',
            'processing_status' => 'completed',
            'url' => $url,
            'uploaded_by' => $user->id,
        ]);
    }

    private function isSafeHttpUrl(string $url): bool
    {
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = (string) parse_url($url, PHP_URL_HOST);

        return in_array($scheme, ['http', 'https'], true) && $host !== '';
    }

    private function sanitizeFilename(string $name, string $extension): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $base);
        $base = (string) preg_replace('/[^\pL\pN ._\-()]+/u', '_', $base);
        $base = trim($base, " ._-");

        if ($base === '') {
            $base = 'attachment';
        }

        if ($extension !== '' && ! str_ends_with(strtolower($base), '.'.$extension)) {
            $base .= '.'.$extension;
        }

        return Str::limit($base, 180, '');
    }

    private function formatSize(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? round($bytes / (1024 * 1024), 1).' MB'
            : round($bytes / 1024).' KB';
    }
}
