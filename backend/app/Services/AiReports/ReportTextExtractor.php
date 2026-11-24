<?php

namespace App\Services\AiReports;

use App\Models\OcrProcessing;
use App\Models\Report;
use RuntimeException;

/**
 * Assembles the plain text the AI analyzes for a report's latest version.
 *
 * Primary source is the completed OCR runs attached to the files of the
 * latest report version. When a report was submitted as structured text
 * (no uploaded document), the report's own narrative fields are used as a
 * grounded fallback so summarization/validation remain available. Never
 * invents text.
 */
final class ReportTextExtractor
{
    /**
     * @return array{text: string, confidence: float, sources: int, source: string}
     */
    public function extract(Report $report): array
    {
        $texts = [];
        $confidences = [];
        $sources = 0;

        foreach ($report->versions()->latest('id')->take(1)->get() as $version) {
            foreach ($version->files as $file) {
                $ocr = $file->ocrProcessings()
                    ->where('status', 'completed')
                    ->latest('id')
                    ->first();

                if (! $ocr instanceof OcrProcessing) {
                    continue;
                }

                $texts[] = (string) $ocr->raw_text;
                $confidences[] = (float) $ocr->confidence_score;
                $sources++;
            }
        }

        $text = trim(implode("\n\n", array_filter($texts)));

        if ($text === '' || $sources === 0) {
            $text = $this->reportFieldText($report);
            $confidence = 1.0;

            if ($text === '') {
                throw new RuntimeException('No completed OCR text or report narrative content is available for the latest report version.');
            }

            return [
                'text' => $text,
                'confidence' => $confidence,
                'sources' => 0,
                'source' => 'report_fields',
            ];
        }

        $confidence = $confidences === []
            ? 0.0
            : array_sum($confidences) / count($confidences);

        return [
            'text' => $text,
            'confidence' => round(min(1.0, max(0.0, $confidence)), 4),
            'sources' => $sources,
            'source' => 'ocr',
        ];
    }

    /**
     * Build grounded text from the report's structured narrative fields.
     */
    private function reportFieldText(Report $report): string
    {
        $sections = [
            'Report Description' => $report->content ?? $report->description,
            'Accomplishments' => $report->accomplishments,
            'Completed Tasks' => $report->completed_tasks_summary,
            'Challenges Encountered' => $report->challenges_encountered,
            'Next Plans' => $report->next_plans,
            'References' => $report->references ?? $report->remarks,
        ];

        $parts = [];

        foreach ($sections as $label => $value) {
            $value = is_string($value) ? trim(strip_tags($value)) : '';

            if ($value !== '') {
                $parts[] = $label.":\n".$value;
            }
        }

        return trim(implode("\n\n", $parts));
    }
}
