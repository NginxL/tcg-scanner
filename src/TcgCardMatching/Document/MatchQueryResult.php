<?php

namespace App\TcgCardMatching\Document;

use App\Shared\TcgCard\Document\TcgCard;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ODM\MongoDB\Mapping\Annotations as ODM;
use Doctrine\ODM\MongoDB\Types\Type;
use Symfony\Component\Uid\UuidV7;

#[ODM\Document]
class MatchQueryResult
{
    #[ODM\Id(type: Type::UUID, strategy: 'AUTO')]
    public readonly ?UuidV7 $id;

    #[ODM\ReferenceMany(targetDocument: TcgCard::class)]
    public Collection $matches;

    #[ODM\Index(expireAfterSeconds: 3600)]
    #[ODM\Field(type: 'date')]
    public readonly \DateTimeInterface $createdAt;

    /**
     * @var ArrayCollection<MatchCandidate>
     */
    public readonly ArrayCollection $rawMatches;

    public function __construct(
        #[ODM\Field(type: Type::STRING)]
        public string $objectDescription,
        MatchCandidate ...$matches
    ) {
        $this->matches = new ArrayCollection(array_map(fn (MatchCandidate $candidate) => $candidate->tcgCard, $matches));
        $this->createdAt = new \DateTimeImmutable();
        $this->rawMatches = new ArrayCollection($matches);
    }
}
