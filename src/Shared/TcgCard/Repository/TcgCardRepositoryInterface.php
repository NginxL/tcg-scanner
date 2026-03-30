<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Repository;

use App\Shared\TcgCard\Entity\TcgCard;

interface TcgCardRepositoryInterface
{
    /**
     * @param array<string, mixed> $criteria
     * @param array<string, string>|null $orderBy
     * @return TcgCard|null
     */
    public function findOneBy(array $criteria, ?array $orderBy = null): ?object;

    /**
     * @param array<string, mixed> $criteria
     * @param array<string, string>|null $orderBy
     * @return list<TcgCard>
     */
    public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array;

    public function create(TcgCard $tcgCard): void;
}
