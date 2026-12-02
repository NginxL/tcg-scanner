<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation\Report;

use App\TcgCardMatching\Evaluation\Statistics\EvaluationSummary;
use App\TcgCardMatching\Evaluation\Statistics\ScoreDistribution;
use App\TcgCardMatching\Evaluation\Statistics\ThresholdRow;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The numbers of an evaluation as console output: hit rates, score distributions and the threshold table.
 */
final class SummaryPrinter
{
    public function print(SymfonyStyle $io, EvaluationSummary $summary): void
    {
        $io->section(\sprintf('Results: %d photos answered%s', $summary->evaluated, $summary->failed > 0 ? \sprintf(', %d without an answer (left out of every number)', $summary->failed) : ''));
        if ($summary->evaluated === 0) {
            $io->warning('No photo got an answer, so there is nothing to count.');

            return;
        }
        $this->printHitRates($io, $summary);
        $io->section('Scores (minimum / lower quartile / median / upper quartile / maximum)');
        $io->table(['', 'Photos', 'Min', 'Q1', 'Median', 'Q3', 'Max'], array_values(array_filter([
            $this->distributionRow('Score of the right card', $summary->expectedScore),
            $this->distributionRow('Score of the best wrong card', $summary->bestWrongScore),
            $this->distributionRow('Margin top-1 minus top-2, top-1 right', $summary->marginHits),
            $this->distributionRow('Margin top-1 minus top-2, top-1 wrong', $summary->marginMisses),
        ], static fn (?array $row): bool => $row !== null)));
        $this->printThresholds($io, $summary);
    }

    private function printHitRates(SymfonyStyle $io, EvaluationSummary $summary): void
    {
        $rows = [];
        foreach ($summary->hitsWithin as $k => $hits) {
            $rows[] = [$k === 1 ? 'Right card is the best candidate (top-1)' : \sprintf('Right card is among the best %d (top-%d)', $k, $k), $hits, $this->percent($summary->rate($hits))];
        }
        $io->table(['', 'Photos', 'Share'], $rows);
        if ($summary->expectedMissing > 0) {
            $io->writeln(\sprintf('The right card is not among the candidates at all for %d %s (the matcher returns at most 10).', $summary->expectedMissing, $summary->expectedMissing === 1 ? 'photo' : 'photos'));
        }
    }

    private function printThresholds(SymfonyStyle $io, EvaluationSummary $summary): void
    {
        $io->section('If the auto-save score were X (other MATCH_* settings as in the web)');
        $io->writeln('Best candidate at X or more and clearly ahead of the runner-up: saved without a question; other photos with candidates are offered to pick from; none shown is "no match".');
        $io->table(
            ['X', 'Auto-saved', 'of which right', 'of which wrong', 'Offered to pick', 'right card offered', 'No match'],
            array_map(fn (ThresholdRow $row): array => [
                number_format($row->threshold, 2),
                $this->count($row->autoSaved, $summary),
                $row->autoSavedCorrect,
                $row->autoSavedWrong(),
                $this->count($row->offered, $summary),
                $row->offeredWithExpected,
                $this->count($row->noMatch, $summary),
            ], $summary->thresholds),
        );
    }

    /**
     * @return list<string|int>|null
     */
    private function distributionRow(string $label, ?ScoreDistribution $distribution): ?array
    {
        if (! $distribution instanceof ScoreDistribution) {
            return null;
        }

        return [$label, $distribution->count, ...array_map($this->score(...), [$distribution->min, $distribution->q1, $distribution->median, $distribution->q3, $distribution->max])];
    }

    private function count(int $count, EvaluationSummary $summary): string
    {
        return \sprintf('%d (%s)', $count, $this->percent($summary->rate($count)));
    }

    private function percent(float $rate): string
    {
        return number_format($rate * 100, 1) . ' %';
    }

    private function score(float $score): string
    {
        return number_format($score, 4);
    }
}
