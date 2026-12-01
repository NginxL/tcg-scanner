<?php

declare(strict_types=1);

namespace App\TcgCardMatching\UseCase;

use App\Shared\TcgCard\Entity\TcgCard;

final readonly class MatchResult
{
    /**
     * @param list<MatchResultCandidate> $candidates
     */
    public function __construct(
        public array $candidates,
    ) {
    }

    /**
     * @return list<array{score: float, tcgCard: array{name: string|null, findId: string|null}}>
     */
    public function toArray(): array
    {
        return array_map(
            static fn (MatchResultCandidate $c): array => [
                'score' => $c->score,
                'tcgCard' => [
                    'name' => $c->card->getName(),
                    'findId' => $c->card->getFindId()?->value(),
                ],
            ],
            $this->candidates,
        );
    }
}
