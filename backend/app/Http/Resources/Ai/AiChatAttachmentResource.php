<?php

namespace App\Http\Resources\Ai;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public, non-secret metadata for a JPC AIDE chat attachment.
 *
 * `storage_path`, `stored_filename` and extracted text are intentionally
 * excluded. Downloads use the authorised endpoint encoded in `download_url`.
 */
class AiChatAttachmentResource extends JsonResource
{
    public function toArray($request): array
    {
        $extension = $this->stored_filename
            ? strtolower(pathinfo((string) $this->stored_filename, PATHINFO_EXTENSION))
            : null;

        return [
            'id' => $this->id,
            'original_filename' => $this->original_filename,
            'mime_type' => $this->mime_type,
            'file_size' => $this->file_size,
            'extension' => $extension,
            'processing_status' => $this->processing_status,
            'processing_error' => $this->processing_error,
            'url' => $this->url,
            'download_url' => $this->storage_path
                ? '/api/v1/employee/ai-assistant/attachments/'.$this->id.'/download'
                : null,
            'created_at' => $this->created_at,
        ];
    }
}
