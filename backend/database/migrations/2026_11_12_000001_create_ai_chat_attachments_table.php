<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * JPC AIDE chat attachments.
     *
     * Files are stored on a private disk; only descriptive metadata is kept in
     * MySQL. `storage_path` is never exposed by the API — downloads go through
     * an authorised controller endpoint. Shared links are stored in `url`
     * (no file), so `storage_path` and `stored_filename` stay nullable.
     */
    public function up(): void
    {
        Schema::create('ai_chat_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')
                ->constrained('ai_chat_messages')
                ->cascadeOnDelete();
            $table->string('original_filename');
            $table->string('stored_filename')->nullable();
            $table->string('mime_type', 191)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('storage_path', 1024)->nullable();
            $table->string('processing_status', 32)->default('pending');
            $table->longText('extracted_text')->nullable();
            $table->string('url', 2048)->nullable();
            $table->string('processing_error', 500)->nullable();
            $table->foreignId('uploaded_by')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->timestamps();

            $table->index('message_id');
            $table->index('processing_status');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_chat_attachments');
    }
};
