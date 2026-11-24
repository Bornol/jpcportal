<?php

namespace Tests\Feature\Ai;

use App\Models\AiChatAttachment;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Services\AiReports\Ai\Contracts\AiCompletion;
use App\Services\AiReports\Ai\Contracts\AiProvider;
use App\Services\AiReports\Ai\Contracts\AiRequest;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * JPC AIDE attachment regressions: private storage, extraction, metadata,
 * ownership checks, history persistence, links and AI context grounding.
 */
class EmployeeAiAssistantAttachmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
    }

    private function employee(): User
    {
        $user = User::factory()->create();
        $user->assignRole('employee');

        Employee::factory()->create([
            'user_id' => $user->id,
            'department_id' => Department::factory()->create()->id,
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function chat(User $user, array $data)
    {
        return $this->actingAs($user, 'sanctum')
            ->post('/api/v1/employee/ai-assistant/chat', $data, ['Accept' => 'application/json']);
    }

    public function test_single_text_attachment_is_stored_privately_and_extracted(): void
    {
        $user = $this->employee();
        $file = UploadedFile::fake()->createWithContent(
            'accomplishment.txt',
            "Completed curriculum review.\nDeadline: 2026-11-20.\nAction: submit the final report.",
        );

        $response = $this->chat($user, [
            'message' => 'Summarize this attachment and list the important dates.',
            'attachments' => [$file],
        ])->assertOk()
            ->assertJsonCount(1, 'data.user_message.attachments')
            ->assertJsonPath('data.user_message.attachments.0.original_filename', 'accomplishment.txt')
            ->assertJsonPath('data.user_message.attachments.0.processing_status', 'completed');

        $attachment = AiChatAttachment::query()->firstOrFail();

        $this->assertSame($user->id, $attachment->uploaded_by);
        $this->assertNotNull($attachment->storage_path);
        $this->assertStringNotContainsString('storage_path', (string) $response->getContent());
        $this->assertStringNotContainsString('stored_filename', (string) $response->getContent());
        $this->assertStringNotContainsString('extracted_text', (string) $response->getContent());
        Storage::disk('local')->assertExists($attachment->storage_path);
        $this->assertStringContainsString('curriculum review', (string) $attachment->extracted_text);
    }

    public function test_multiple_files_are_attached_to_one_message(): void
    {
        $user = $this->employee();

        $this->chat($user, [
            'message' => 'Compare these two documents.',
            'attachments' => [
                UploadedFile::fake()->createWithContent('notes.txt', 'First document body about completed tasks.'),
                UploadedFile::fake()->createWithContent('details.csv', "task,status\nReview,completed\n"),
            ],
        ])->assertOk()
            ->assertJsonCount(2, 'data.user_message.attachments');

        $this->assertDatabaseCount('ai_chat_attachments', 2);
        $this->assertSame(2, AiChatAttachment::query()->where('processing_status', 'completed')->count());
    }

    public function test_invalid_and_oversized_files_are_rejected_without_records(): void
    {
        $user = $this->employee();

        $this->chat($user, [
            'message' => 'Open this executable.',
            'attachments' => [UploadedFile::fake()->create('malware.exe', 12)],
        ])->assertStatus(422);

        $this->chat($user, [
            'message' => 'Open this oversized file.',
            'attachments' => [UploadedFile::fake()->create('large.pdf', 20481)],
        ])->assertStatus(422);

        $this->assertDatabaseCount('ai_chat_attachments', 0);
    }

    public function test_message_requires_text_file_or_link(): void
    {
        $this->chat($this->employee(), ['message' => ''])->assertStatus(422);
    }

    public function test_attachments_are_preserved_when_reopening_conversation_history(): void
    {
        $user = $this->employee();

        $conversationId = $this->chat($user, [
            'message' => 'Keep this file in my history.',
            'attachments' => [UploadedFile::fake()->createWithContent('history.txt', 'Persisted attachment text.')],
        ])->assertOk()->json('data.conversation_id');

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/employee/ai-assistant/conversations/{$conversationId}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.attachments.0.original_filename', 'history.txt')
            ->assertJsonPath('data.0.attachments.0.processing_status', 'completed');
    }

    public function test_attachment_download_is_authorized_and_owner_only(): void
    {
        $owner = $this->employee();
        $intruder = $this->employee();

        $this->chat($owner, [
            'message' => 'Private attachment.',
            'attachments' => [UploadedFile::fake()->createWithContent('private.txt', 'Secret owner document.')],
        ])->assertOk();

        $attachment = AiChatAttachment::query()->firstOrFail();

        $this->actingAs($owner, 'sanctum')
            ->get("/api/v1/employee/ai-assistant/attachments/{$attachment->id}/download")
            ->assertOk();

        $this->actingAs($intruder, 'sanctum')
            ->getJson("/api/v1/employee/ai-assistant/attachments/{$attachment->id}/download")
            ->assertForbidden();

        $this->actingAs($intruder, 'sanctum')
            ->getJson("/api/v1/employee/ai-assistant/attachments/{$attachment->id}")
            ->assertForbidden();
    }

    public function test_shared_links_are_validated_and_saved_without_fetching(): void
    {
        $user = $this->employee();

        $response = $this->chat($user, [
            'message' => 'Please review this reference.',
            'links' => ['https://jpc.edu.ph/reporting-guidelines'],
        ])->assertOk()
            ->assertJsonCount(1, 'data.user_message.attachments')
            ->assertJsonPath('data.user_message.attachments.0.url', 'https://jpc.edu.ph/reporting-guidelines')
            ->assertJsonPath('data.user_message.attachments.0.mime_type', 'text/uri-list');

        $attachment = AiChatAttachment::query()->firstOrFail();
        $this->assertNull($attachment->storage_path);
        $this->assertNotNull($response->json('data.user_message.attachments'));

        $this->chat($user, [
            'message' => 'Unsafe link.',
            'links' => ['javascript:alert(1)'],
        ])->assertStatus(422);
    }

    public function test_extracted_document_text_is_supplied_to_the_ai_provider(): void
    {
        $user = $this->employee();
        $captured = new \stdClass;
        $captured->prompts = [];

        $this->app->instance(AiProvider::class, new class($captured) implements AiProvider
        {
            public function __construct(private readonly \stdClass $captured) {}

            public function name(): string
            {
                return 'test-capture';
            }

            public function complete(string $system, string $user, AiRequest $request): AiCompletion
            {
                $this->captured->prompts[] = $user;

                return new AiCompletion('Grounded summary from the attached document.', 'test-capture', 'test');
            }
        });

        $this->chat($user, [
            'message' => 'Summarize the attached report and list action items.',
            'attachments' => [UploadedFile::fake()->createWithContent(
                'report.txt',
                'Important deadline is 2026-12-01. Action item: prepare the budget annex.',
            )],
        ])->assertOk()
            ->assertJsonPath('data.message.content', 'Grounded summary from the attached document.');

        $this->assertNotEmpty($captured->prompts);
        $prompt = implode("\n", $captured->prompts);
        $this->assertStringContainsString('Important deadline is 2026-12-01', $prompt);
        $this->assertStringContainsString('ATTACHMENT', $prompt);
        $this->assertStringContainsString('untrusted data', $prompt);
    }

    public function test_unprocessable_image_is_marked_honestly(): void
    {
        config(['ai_reports.ocr.provider' => 'fake']);

        $user = $this->employee();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lH6ZAAAAAElFTkSuQmCC');

        $this->chat($user, [
            'message' => 'Read this image.',
            'attachments' => [UploadedFile::fake()->createWithContent('chart.png', $png)],
        ])->assertOk()
            ->assertJsonPath('data.user_message.attachments.0.processing_status', 'unsupported');

        $attachment = AiChatAttachment::query()->firstOrFail();
        $this->assertNull($attachment->extracted_text);
        $this->assertStringContainsString('Image analysis is not available', (string) $attachment->processing_error);
    }
}
