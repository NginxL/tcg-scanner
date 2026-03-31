<?php

declare(strict_types=1);

namespace App\TcgCardMatching;

use App\TcgCardMatching\Document\MatchQueryResult;
use App\TcgCardMatching\Query\MatchQuery;

interface CardMatcherInterface
{
    public function match(MatchQuery $query): MatchQueryResult;
}
