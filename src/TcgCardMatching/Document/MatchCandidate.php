<?php

namespace App\TcgCardMatching\Document;

use App\Shared\TcgCard\Document\TcgCard;
use Doctrine\ODM\MongoDB\Mapping\Annotations as ODM;

#[ODM\QueryResultDocument]
class MatchCandidate
{
    #[ODM\EmbedOne(targetDocument: TcgCard::class)]
    public TcgCard $tcgCard;

    #[ODM\Field(type: 'float')]
    public float $score;
}
