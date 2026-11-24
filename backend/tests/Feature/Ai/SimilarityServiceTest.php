<?php

namespace Tests\Feature\Ai;

use App\Models\Report;
use App\Services\AiReports\SimilarityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Similarity detection is advisory: it reports overlap scores and matched
 * passages, and never asserts plagiarism. These tests exercise the real
 * service against persisted report rows.
 */
class SimilarityServiceTest extends TestCase
{
    use RefreshDatabase;

    private const SHARED_TEXT = 'The team completed the annual curriculum review and documented all findings for the committee. '
        .'The faculty submitted revised syllabi covering every required learning outcome. '
        .'Evaluation results were consolidated into a final evidence based report for review.';

    public function test_identical_reports_score_as_highly_similar(): void
    {
        $service = new SimilarityService;
        $left = Report::factory()->create(['content' => self::SHARED_TEXT]);
        $right = Report::factory()->create(['content' => self::SHARED_TEXT]);

        $score = $service->compare($left, $right);

        $this->assertSame(1.0, $score);
        $this->assertSame('highly_similar', $service->status($score));
    }

    public function test_matching_passages_are_reported_with_scores(): void
    {
        $service = new SimilarityService;
        $left = Report::factory()->create(['content' => self::SHARED_TEXT]);
        $right = Report::factory()->create(['content' => self::SHARED_TEXT.' Additional closing note for the department.']);

        $passages = $service->matchingPassages($left, $right);

        $this->assertNotEmpty($passages);
        $this->assertArrayHasKey('source_excerpt', $passages[0]);
        $this->assertArrayHasKey('matched_excerpt', $passages[0]);
        $this->assertArrayHasKey('score', $passages[0]);
        $this->assertGreaterThanOrEqual(60.0, $passages[0]['score']);
        $this->assertLessThanOrEqual(100.0, $passages[0]['score']);
    }

    public function test_unrelated_reports_score_as_normal(): void
    {
        $service = new SimilarityService;
        $left = Report::factory()->create(['content' => self::SHARED_TEXT]);
        $right = Report::factory()->create([
            'content' => 'Inventory of laboratory equipment was updated. Procurement requests were filed for missing items. '
                .'Safety inspections passed with no blocking findings.',
        ]);

        $score = $service->compare($left, $right);

        $this->assertLessThan(0.7, $score);
        $this->assertSame('normal', $service->status($score));
    }
}
