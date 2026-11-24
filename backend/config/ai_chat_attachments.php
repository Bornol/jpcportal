<?php

return [

    /*
    |--------------------------------------------------------------------------
    | JPC AIDE Chat Attachments
    |--------------------------------------------------------------------------
    |
    | Limits and the strict allow-list used by the employee AI assistant.
    | Files are stored on the private local disk, never under public storage.
    |
    */

    'max_file_size_kb' => (int) env('AI_CHAT_MAX_FILE_SIZE_KB', 20480),

    'max_attachments' => (int) env('AI_CHAT_MAX_ATTACHMENTS', 5),

    'max_links' => (int) env('AI_CHAT_MAX_LINKS', 5),

    'disk' => env('AI_CHAT_FILES_DISK', 'local'),

    'directory' => env('AI_CHAT_FILES_DIRECTORY', 'ai-assistant'),

    /*
    | Extension => accepted MIME types (from fileinfo, not the client header).
    | Unknown/executable extensions are rejected outright.
    */
    'allowed_mime_types' => [
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', 'application/octet-stream'],
        'docx' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
            'application/octet-stream',
        ],
        'xls' => ['application/vnd.ms-excel', 'application/octet-stream'],
        'xlsx' => [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/zip',
            'application/octet-stream',
        ],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/octet-stream'],
        'pptx' => [
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/zip',
            'application/octet-stream',
        ],
        'txt' => ['text/plain', 'application/octet-stream'],
        'csv' => [
            'text/csv',
            'text/plain',
            'application/csv',
            'application/vnd.ms-excel',
            'application/octet-stream',
        ],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
    ],

    'allowed_extensions' => [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'txt', 'csv', 'jpg', 'jpeg', 'png', 'webp',
    ],

    /*
    | Bound the text handed to the LLM per attachment and in total so a single
    | large spreadsheet cannot consume the whole prompt budget.
    */
    'max_extracted_chars' => (int) env('AI_CHAT_MAX_EXTRACTED_CHARS', 120000),

    'max_context_chars' => (int) env('AI_CHAT_MAX_CONTEXT_CHARS', 30000),

];
