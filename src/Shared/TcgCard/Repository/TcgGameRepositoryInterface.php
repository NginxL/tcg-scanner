<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Repository;

use App\Shared\TcgCard\Entity\TcgGame;

interface TcgGameRepositoryInterface
{
    /**
     * @return list<TcgGame>
     */
    public function findAll(): array;

    public function createOrGet(string $name, string $language, string $logo): TcgGame;

    /**
     * @param array<string, mixed> $criteria
     * @param array<string, string>|null $orderBy
     */
    public function findOneBy(array $criteria, ?array $orderBy = null): ?object;
}
