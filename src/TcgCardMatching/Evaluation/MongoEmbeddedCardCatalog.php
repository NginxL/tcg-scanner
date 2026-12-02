<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation;

use App\Shared\TcgCard\Document\TcgCard;
use App\Shared\TcgCard\Entity\TcgSet;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Query\Builder;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MongoEmbeddedCardCatalog implements EmbeddedCardCatalogInterface
{
    public function __construct(
        private DocumentManager $dm,
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function countEmbedded(): int
    {
        $count = $this->embedded($this->dm->createQueryBuilder(TcgCard::class))->count()->getQuery()->execute();

        return \is_int($count) ? $count : 0;
    }

    #[\Override]
    public function isSearchIndexQueryable(): bool
    {
        $indexes = $this->dm->getDocumentCollection(TcgCard::class)->listSearchIndexes([
            'name' => 'default',
        ]);
        foreach ($indexes as $index) {
            return ($index instanceof \ArrayAccess || \is_array($index)) && ($index['queryable'] ?? false) === true;
        }

        return false;
    }

    /**
     * @param list<string> $findIds
     *
     * @return array<string, bool>
     */
    #[\Override]
    public function lookup(array $findIds): array
    {
        $known = [];
        foreach (array_chunk($findIds, 500) as $chunk) {
            foreach ($this->findIdsIn($chunk, false) as $findId) {
                $known[$findId] = false;
            }
            foreach ($this->findIdsIn($chunk, true) as $findId) {
                $known[$findId] = true;
            }
        }

        return $known;
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function embeddedFindIds(?string $game): array
    {
        $builder = $this->embedded($this->dm->createQueryBuilder(TcgCard::class));
        if ($game !== null) {
            $builder->field('findId')->in($this->findIdsOfGame($game));
        }

        return $this->findIdsOf($builder);
    }

    #[\Override]
    public function firstImageUrl(string $findId): ?string
    {
        $document = $this->dm->createQueryBuilder(TcgCard::class)
            ->hydrate(false)
            ->select('imageUrls')
            ->field('findId')->equals($findId)
            ->getQuery()->getSingleResult();
        $urls = \is_array($document) ? ($document['imageUrls'] ?? []) : [];
        $url = \is_array($urls) ? ($urls[0] ?? null) : null;

        return \is_string($url) ? $url : null;
    }

    private function embedded(Builder $builder): Builder
    {
        $builder->field('embeddingVector')->notEqual(null);

        return $builder;
    }

    /**
     * @param list<string> $findIds
     *
     * @return list<string>
     */
    private function findIdsIn(array $findIds, bool $withEmbedding): array
    {
        $builder = $this->dm->createQueryBuilder(TcgCard::class)->field('findId')->in($findIds);

        return $this->findIdsOf($withEmbedding ? $this->embedded($builder) : $builder);
    }

    /**
     * @return list<string>
     */
    private function findIdsOf(Builder $builder): array
    {
        $documents = $builder->hydrate(false)->select('findId')->sort('findId', 'asc')->getQuery()->execute();
        $findIds = [];
        if (\is_iterable($documents)) {
            foreach ($documents as $document) {
                $findId = \is_array($document) ? ($document['findId'] ?? null) : null;
                if (\is_string($findId)) {
                    $findIds[] = $findId;
                }
            }
        }

        return $findIds;
    }

    /**
     * @return list<string>
     */
    private function findIdsOfGame(string $game): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c.findId')
            ->from(TcgSet::class, 's')
            ->join('s.cards', 'c')
            ->join('s.tcgGame', 'g')
            ->where('g.name = :game')
            ->setParameter('game', $game)
            ->getQuery()->getScalarResult();

        $findIds = [];
        foreach ($rows as $row) {
            if (\is_array($row) && \is_string($row['findId'] ?? null)) {
                $findIds[$row['findId']] = true;
            }
        }

        return array_map(strval(...), array_keys($findIds));
    }
}
