<?php

namespace App\Document;

use Doctrine\ODM\MongoDB\Mapping\Annotations as ODM;
#[ODM\QueryResultDocument]
class MatchCandidate
{
    #[ODM\EmbedOne(targetDocument: TcgCard::class)]
    public TcgCard $tcgCard;

    #[ODM\Field(type: 'float')]
    public float $score;
}
