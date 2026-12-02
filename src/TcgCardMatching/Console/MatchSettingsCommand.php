<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Console;

use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Rerank\ChainReranker;
use App\TcgCardMatching\Rerank\RerankSettings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Shows the effective matching settings. Building MatchPolicy validates them, so the container entrypoint runs this
 * command and a wrong MATCH_* value stops the start with a message instead of failing the first scan.
 */
#[AsCommand(
    name: 'app:match:settings',
    description: 'Validate and show the matching settings (MATCH_* environment variables)',
)]
final readonly class MatchSettingsCommand
{
    public function __construct(
        private MatchPolicy $policy,
        private RerankSettings $rerank,
        private ChainReranker $chain,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->definitionList(
            [
                'MATCH_MIN_SCORE (show candidates above)' => $this->policy->minScore,
            ],
            [
                'MATCH_MAX_CANDIDATES (candidates shown)' => $this->policy->maxCandidates,
            ],
            [
                'MATCH_AUTO_SAVE_SCORE (save on its own from)' => $this->policy->autoSaveScore,
            ],
            [
                'MATCH_AUTO_SAVE_MARGIN (lead over the runner-up)' => $this->policy->autoSaveMargin,
            ],
            [
                'MATCH_RERANKER (second opinion on unclear scans)' => $this->rerank->enabled() ? implode(',', $this->rerank->rerankers) : RerankSettings::NONE,
            ],
            [
                'MATCH_RERANK_AUTO_SAVE (a pick is saved on its own)' => $this->rerank->autoSave ? 'yes' : 'no',
            ],
            [
                'second opinions ready to ask' => \count($this->chain),
            ],
            [
                'MATCH_OCR_TIMEOUT (seconds for reading the card number)' => $this->rerank->ocrTimeout,
            ],
            [
                'numCandidates of the vector search' => $this->policy->numCandidates(),
            ],
        );

        return Command::SUCCESS;
    }
}
