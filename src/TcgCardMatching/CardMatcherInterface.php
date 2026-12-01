<?php

declare(strict_types=1);

namespace App\TcgCardMatching;

use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Query\MatchQuery;

interface CardMatcherInterface
{
    /**
     * @return list<MatchCandidate> the nearest cards with their score, best first; empty when nothing is recognised
     */
    public function match(MatchQuery $query): array;
}
