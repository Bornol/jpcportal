<?php

namespace App\Services\AI;

use App\Models\ReportFile;
use App\Services\AiReports\Ocr\EmbeddedTextExtractor;
use App\Services\AiReports\Ocr\GoogleVisionOcrService;
use Illuminate\Support\Facades\Log;
use Throwable;
use ZipArchive;

/**
 * Best-effort, private text extraction for JPC AIDE chat attachments.
 *
 * The extractor is deliberately honest: when a file's text cannot be read it
 * returns `unsupported`/`failed` with a user-safe reason instead of inventing
 * content. Only documents that yield real text are marked `completed`.
 */
class AiChatDocumentExtractor
{
    public function __construct(
        private readonly EmbeddedTextExtractor $embedded,
    ) {}

    /**
     * @return array{status: string, text: ?string, error: ?string}
     */
    public function extract(string $absolutePath, string $extension, string $mimeType): array
    {
        $extension = strtolower($extension);

        try {
            return match ($extension) {
                'txt', 'csv' => $this->plainText($absolutePath),
                'pdf' => $this->pdf($absolutePath),
                'docx' => $this->docx($absolutePath),
                'doc' => $this->legacyBinary($absolutePath, 'Word (.doc)'),
                'xlsx' => $this->xlsx($absolutePath),
                'xls' => $this->legacyBinary($absolutePath, 'Excel (.xls)'),
                'pptx' => $this->pptx($absolutePath),
                'ppt' => $this->legacyBinary($absolutePath, 'PowerPoint (.ppt)'),
                'jpg', 'jpeg', 'png', 'webp' => $this->image($absolutePath, $mimeType, $extension),
                default => $this->unsupported('This file type is not supported for text extraction.'),
            };
        } catch (Throwable $e) {
            Log::warning('JPC AIDE attachment extraction failed', [
                'extension' => $extension,
                'error' => $e->getMessage(),
            ]);

            return $this->failed('The file could not be read. You can still download it from this conversation.');
        }
    }

    /**
     * @return array{status: string, text: ?string, error: ?string}
     */
    private function plainText(string $path): array
    {
        $raw = $this->read($path, 5_000_000);

        if ($raw === null) {
            return $this->failed('The file could not be read.');
        }

        $text = $this->normalizeText($raw);

        return $text !== ''
            ? $this->completed($text)
            : $this->unsupported('The file is empty, so there is no text to analyze.');
    }

    /**
     * @return array{status: string, text: ?string, error: ?string}
     */
    private function pdf(string $path): array
    {
        $text = $this->embedded->fromPdf($path);

        if ($text === null) {
            $text = $this->pdfFromCompressedStreams($path);
        }

        return $text !== null && trim($text) !== ''
            ? $this->completed($text)
            : $this->unsupported('This PDF has no selectable text (it may be a scanned document). JPC AIDE cannot summarize it until OCR is configured.');
    }

    /**
     * @return array{status: string, text: ?string, error: ?string}
     */
    private function docx(string $path): array
    {
        $text = $this->embedded->fromDocx($path);

        return $text !== null && trim($text) !== ''
            ? $this->completed($text)
            : $this->unsupported('No readable text was found inside this Word document.');
    }

    /**
     * @return array{status: string, text: ?string, error: ?string}
     */
    private function xlsx(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return $this->unsupported('This spreadsheet could not be opened.');
        }

        try {
            $shared = $this->xlsxSharedStrings($zip);
            $lines = [];

            for ($index = 1; $index <= 50; $index++) {
                $xml = $zip->getFromName("xl/worksheets/sheet{$index}.xml");

                if ($xml === false) {
                    break;
                }

                foreach ($this->xlsxRows($xml, $shared) as $row) {
                    if ($row !== '') {
                        $lines[] = $row;
                    }
                }
            }
        } finally {
            $zip->close();
        }

        $text = trim(implode("\n", $lines));

        return $text !== ''
            ? $this->completed($text)
            : $this->unsupported('No readable cells were found inside this spreadsheet.');
    }

    /**
     * @return array{status: string, text: ?string, error: ?string}
     */
    private function pptx(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return $this->unsupported('This presentation could not be opened.');
        }

        try {
            $lines = [];

            for ($index = 1; $index <= 200; $index++) {
                $xml = $zip->getFromName("ppt/slides/slide{$index}.xml");

                if ($xml === false) {
                    break;
                }

                if (preg_match_all('/<a:t[^>]*>(.*?)<\/a:t>/s', $xml, $matches)) {
                    foreach ($matches[1] as $value) {
                        $clean = $this->decodeXml($value);

                        if ($clean !== '') {
                            $lines[] = $clean;
                        }
                    }
                }
            }
        } finally {
            $zip->close();
        }

        $text = trim(implode("\n", $lines));

        return $text !== ''
            ? $this->completed($text)
            : $this->unsupported('No readable text was found inside this presentation.');
    }

    /**
     * Legacy binary Office files have no bundled parser. Extract printable
     * runs (including UTF-16LE) as a best effort; never synthesize content.
     *
     * @return array{status: string, text: ?string, error: ?string}
     */
    private function legacyBinary(string $path, string $label): array
    {
        $raw = $this->read($path, 8_000_000);

        if ($raw === null) {
            return $this->failed('The file could not be read.');
        }

        $segments = [];

        if (preg_match_all('/[\x20-\x7E\r\n\t]{5,}/', $raw, $matches)) {
            $segments = array_merge($segments, $matches[0]);
        }

        if (preg_match_all('/(?:[\x20-\x7E]\x00){4,}/', $raw, $matches)) {
            foreach ($matches[0] as $utf16) {
                $converted = @mb_convert_encoding($utf16, 'UTF-8', 'UTF-16LE');
                if (is_string($converted) && trim($converted) !== '') {
                    $segments[] = $converted;
                }
            }
        }

        $text = $this->normalizeText(implode("\n", $segments));

        if (mb_strlen($text) < 20) {
            return $this->unsupported(
                "This legacy {$label} file could not be read automatically. Save it as a modern Office format (.docx/.xlsx/.pptx) or PDF, then upload it again."
            );
        }

        return $this->completed($text);
    }

    /**
     * @return array{status: string, text: ?string, error: ?string}
     */
    private function image(string $path, string $mimeType, string $extension): array
    {
        $provider = strtolower(trim((string) config('ai_reports.ocr.provider', 'fake')));

        if ($provider !== 'google_vision') {
            return $this->unsupported(
                'Image analysis is not available with the configured OCR provider. Ask your administrator to configure an image-capable OCR/AI provider.'
            );
        }

        $file = new ReportFile([
            'original_filename' => 'chat-attachment.'.$extension,
            'storage_disk' => config('ai_chat_attachments.disk', 'local'),
            'file_path' => $this->relativePath($path),
            'mime_type' => $mimeType,
            'file_size' => @filesize($path) ?: 0,
        ]);

        $result = app(GoogleVisionOcrService::class)->extract($file);
        $text = trim((string) $result->rawText);

        return $text !== ''
            ? $this->completed($text)
            : $this->unsupported('No readable text was detected in this image.');
    }

    /**
     * Decompress PDF content streams and mine text operators. This supplements
     * the dependency-free extractor for PDFs whose text is Flate-compressed.
     */
    private function pdfFromCompressedStreams(string $path): ?string
    {
        $raw = $this->read($path, 12_000_000);

        if ($raw === null || ! preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $matches)) {
            return null;
        }

        $parts = [];

        foreach ($matches[1] as $stream) {
            $decoded = @gzuncompress($stream);

            if ($decoded === false) {
                $decoded = @zlib_decode($stream);
            }

            if ($decoded === false || ! is_string($decoded)) {
                continue;
            }

            if (preg_match_all('/\((?:\\\\.|[^\\\\()])*\)\s*(?:Tj|TJ)/s', $decoded, $hits)) {
                foreach ($hits[0] as $hit) {
                    $inner = (string) preg_replace('/\)\s*(?:Tj|TJ)$/s', '', $hit);
                    $inner = trim($inner, "() \t\r\n");
                    $inner = (string) preg_replace('/\\\\([nrt()\\\\])/', ' ', $inner);
                    $clean = trim((string) preg_replace('/\s+/', ' ', $inner));

                    if (mb_strlen($clean) > 1) {
                        $parts[] = $clean;
                    }
                }
            }
        }

        $text = trim(implode(' ', $parts));

        return $text !== '' ? $text : null;
    }

    /**
     * @return array<int, string>
     */
    private function xlsxSharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');

        if ($xml === false || ! preg_match_all('/<si\b.*?<\/si>/s', $xml, $items)) {
            return [];
        }

        $strings = [];

        foreach ($items[0] as $item) {
            $strings[] = $this->xlsxText($item);
        }

        return $strings;
    }

    /**
     * @param  array<int, string>  $shared
     * @return array<int, string>
     */
    private function xlsxRows(string $xml, array $shared): array
    {
        if (! preg_match_all('/<row\b.*?<\/row>/s', $xml, $rows)) {
            return [];
        }

        $lines = [];

        foreach ($rows[0] as $rowXml) {
            $cells = [];

            if (preg_match_all('/<c\b([^>]*)>(.*?)<\/c>/s', $rowXml, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $attrs = $match[1];
                    $body = $match[2];
                    $type = preg_match('/\bt="([^"]+)"/', $attrs, $typeMatch) ? $typeMatch[1] : '';
                    $value = '';

                    if ($type === 'inlineStr') {
                        $value = $this->xlsxText($body);
                    } elseif (preg_match('/<v[^>]*>(.*?)<\/v>/s', $body, $valueMatch)) {
                        $rawValue = $this->decodeXml($valueMatch[1]);
                        $value = $type === 's'
                            ? ($shared[(int) $rawValue] ?? '')
                            : $rawValue;
                    }

                    if ($value !== '') {
                        $cells[] = $value;
                    }
                }
            }

            $lines[] = trim(implode("\t", $cells));
        }

        return $lines;
    }

    private function xlsxText(string $xml): string
    {
        if (preg_match_all('/<t[^>]*>(.*?)<\/t>/s', $xml, $matches)) {
            return trim(implode(' ', array_map(fn (string $value): string => $this->decodeXml($value), $matches[1])));
        }

        return '';
    }

    private function decodeXml(string $value): string
    {
        $decoded = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_XML1, 'UTF-8');

        return trim((string) preg_replace('/\s+/', ' ', $decoded));
    }

    /**
     * @return array{status: string, text: ?string, error: ?string}
     */
    private function completed(string $text): array
    {
        $limit = (int) config('ai_chat_attachments.max_extracted_chars', 120000);
        $text = $this->truncate($text, $limit);

        return ['status' => 'completed', 'text' => $text, 'error' => null];
    }

    /**
     * @return array{status: string, text: ?string, error: ?string}
     */
    private function unsupported(string $reason): array
    {
        return ['status' => 'unsupported', 'text' => null, 'error' => $reason];
    }

    /**
     * @return array{status: string, text: ?string, error: ?string}
     */
    private function failed(string $reason): array
    {
        return ['status' => 'failed', 'text' => null, 'error' => $reason];
    }

    private function normalizeText(string $raw): string
    {
        $raw = str_replace("\0", '', $raw);

        if (! mb_check_encoding($raw, 'UTF-8')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
            $raw = is_string($converted) ? $converted : $raw;
        }

        return trim((string) preg_replace("/\r\n?/", "\n", $raw));
    }

    private function read(string $path, int $limit): ?string
    {
        $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        if (! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path, false, null, 0, $limit);

        return is_string($raw) ? $raw : null;
    }

    private function truncate(string $text, int $limit): string
    {
        if ($limit <= 0 || mb_strlen($text) <= $limit) {
            return $text;
        }

        return mb_substr($text, 0, $limit)."\n\n[Content truncated]";
    }

    private function relativePath(string $absolutePath): string
    {
        $root = storage_path('app/private');
        $normalized = str_replace('\\', '/', $absolutePath);
        $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/');

        return str_starts_with($normalized, $normalizedRoot.'/')
            ? substr($normalized, strlen($normalizedRoot) + 1)
            : $absolutePath;
    }
}
