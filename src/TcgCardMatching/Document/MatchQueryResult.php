<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Document;

use App\Shared\TcgCard\Document\TcgCard;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;
use Doctrine\ODM\MongoDB\Types\Type;
use Symfony\Component\Uid\UuidV7;

#[ODM\Document]
class MatchQueryResult
{
    #[ODM\Id(type: Type::UUID, strategy: 'AUTO')]
    public ?UuidV7 $id = null; // @phpstan-ignore shipmonk.publicPropertyNotReadonly

    /**
     * @var Collection<int, TcgCard>
     */
    #[ODM\ReferenceMany(targetDocument: TcgCard::class)]
    public Collection $matches; // @phpstan-ignore shipmonk.publicPropertyNotReadonly

    #[ODM\Index(expireAfterSeconds: 3600)]
    #[ODM\Field(type: 'date')]
    public \DateTimeInterface $createdAt; // @phpstan-ignore shipmonk.publicPropertyNotReadonly

    /**
     * @var ArrayCollection<int, MatchCandidate>
     */
    public ArrayCollection $rawMatches; // @phpstan-ignore shipmonk.publicPropertyNotReadonly

    public function __construct(
        #[ODM\Field(type: Type::STRING)] // @phpstan-ignore shipmonk.publicPropertyNotReadonly
        public string $objectDescription,
        MatchCandidate ...$matches
    ) {
        /** @var list<TcgCard> $tcgCards */
        $tcgCards = array_map(static fn (MatchCandidate $candidate): TcgCard => $candidate->tcgCard, $matches);
        $this->matches = new ArrayCollection($tcgCards);
        $this->createdAt = new \DateTimeImmutable();
        /** @var list<MatchCandidate> $matchesList */
        $matchesList = $matches;
        $this->rawMatches = new ArrayCollection($matchesList);
    }
}
