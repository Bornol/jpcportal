<?php

namespace App\Services\AiReports;

use App\Models\Report;

/**
 * Similarity checking between reports submitted for the same task.
 *
 * Compares the tokenized document fingerprints using the Dice coefficient.
 * This is an advisory indicator for the human reviewer — it is never
 * treated as an automatic plagiarism verdict.
 */
final class SimilarityService
{
    public function compare(Report $report, Report $other): float
    {
        $left = $this->fingerprint($this->textOf($report));
        $right = $this->fingerprint($this->textOf($other));

        if ($left === [] || $right === []) {
            return 0.0;
        }

        $intersection = count(array_intersect($left, $right));

        return round(2 * $intersection / (count($left) + count($right)), 4);
    }

    public function status(float $score): string
    {
        if ($score >= (float) config('ai_reports.similarity.highly_similar_threshold', 0.85)) {
            return 'highly_similar';
        }

        if ($score >= (float) config('ai_reports.similarity.similar_threshold', 0.7)) {
            return 'similar';
        }

        return 'normal';
    }

    /**
     * Identify sentence-level passages shared with another report.
     *
     * Passage scores are advisory indicators only — the system never labels
     * similarity as confirmed plagiarism.
     *
     * @return list<array{source_excerpt: string, matched_excerpt: string, score: float}>
     */
    public function matchingPassages(Report $report, Report $other, int $limit = 5): array
    {
        $left = $this->sentences($this->textOf($report));
        $right = $this->sentences($this->textOf($other));

        if ($left === [] || $right === []) {
            return [];
        }

        $matches = [];

        foreach ($left as $sentence) {
            $sourceTokens = $this->fingerprint($sentence);

            if (count($sourceTokens) < 6) {
                continue;
            }

            $bestScore = 0.0;
            $bestMatch = '';

            foreach ($right as $candidate) {
                $candidateTokens = $this->fingerprint($candidate);

                if ($candidateTokens === []) {
                    continue;
                }

                $intersection = count(array_intersect($sourceTokens, $candidateTokens));
                $score = 2 * $intersection / (count($sourceTokens) + count($candidateTokens));

                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestMatch = $candidate;
                }
            }

            if ($bestScore >= 0.6 && $bestMatch !== '') {
                $matches[] = [
                    'source_excerpt' => mb_substr($sentence, 0, 500),
                    'matched_excerpt' => mb_substr($bestMatch, 0, 500),
                    'score' => round($bestScore * 100, 1),
                ];
            }
        }

        usort($matches, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($matches, 0, $limit);
    }

    /**
     * @return list<string>
     */
    private function sentences(string $text): array
    {
        $parts = preg_split('/(?<=[.!?])\s+|\R+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        if ($parts === false) {
            return [];
        }

        return array_values(array_filter(array_map('trim', $parts), fn (string $s) => $s !== ''));
    }

    /**
     * @return list<string>
     */
    private function fingerprint(string $text): array
    {
        $parts = preg_split('/[^a-z0-9]+/i', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);

        if ($parts === false) {
            return [];
        }

        return array_values(array_unique($parts));
    }

    private function textOf(Report $report): string
    {
        try {
            return (new ReportTextExtractor)->extract($report)['text'];
        } catch (\Throwable) {
            return '';
        }
    }
}
