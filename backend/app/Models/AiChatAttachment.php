<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiChatAttachment extends Model
{
    use HasFactory;

    protected $fillable = [
        'message_id',
        'original_filename',
        'stored_filename',
        'mime_type',
        'file_size',
        'storage_path',
        'processing_status',
        'extracted_text',
        'url',
        'processing_error',
        'uploaded_by',
    ];

    /**
     * Internal storage details must never leave the server through the API.
     *
     * @var list<string>
     */
    protected $hidden = [
        'stored_filename',
        'storage_path',
        'extracted_text',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AiChatMessage::class, 'message_id');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function isLink(): bool
    {
        return filled($this->url);
    }

    public function hasUsableText(): bool
    {
        return $this->processing_status === 'completed' && filled($this->extracted_text);
    }
}
