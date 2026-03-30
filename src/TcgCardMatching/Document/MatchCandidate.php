<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Document;

use App\Shared\TcgCard\Document\TcgCard;
use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;

#[ODM\QueryResultDocument]
class MatchCandidate
{
    #[ODM\EmbedOne(targetDocument: TcgCard::class)]
    public TcgCard $tcgCard; // @phpstan-ignore shipmonk.publicPropertyNotReadonly, property.uninitialized

    #[ODM\Field(type: 'float')]
    public float $score; // @phpstan-ignore shipmonk.publicPropertyNotReadonly, property.uninitialized
}
