<?php

declare(strict_types=1);

namespace App\User\Repository;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgSet;
use App\User\Collection\CollectionExportRow;
use App\User\Collection\CollectionFilter;
use App\User\Collection\CollectionImportCounts;
use App\User\Collection\CollectionPage;
use App\User\Collection\CollectionTotals;
use App\User\Collection\FilterOptions;
use App\User\Entity\CollectionEntry;
use App\User\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Clock\ClockInterface;

/**
 * Quantities change with single SQL statements (upsert, UPDATE ... RETURNING), so concurrent requests cannot lose a
 * copy, and a user can only ever touch their own rows because every statement is keyed by the user id.
 *
 * @extends ServiceEntityRepository<CollectionEntry>
 */
class CollectionEntryRepository extends ServiceEntityRepository implements CollectionEntryRepositoryInterface
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($registry, CollectionEntry::class);
    }

    public function add(User $user, TcgCard $card): int
    {
        $quantity = $this->getEntityManager()->getConnection()->fetchOne(
            sprintf(
                'INSERT INTO %1$s (user_id, tcg_card_id, quantity, added_at) VALUES (:user, :card, 1, :now)'
                . ' ON CONFLICT (user_id, tcg_card_id) DO UPDATE SET quantity = %1$s.quantity + 1 RETURNING quantity',
                $this->table(),
            ),
            [
                'user' => $user->getId(),
                'card' => $card->getId(),
                'now' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );

        return \is_int($quantity) ? $quantity : 0;
    }

    public function increase(User $user, TcgCard $card): int
    {
        $quantity = $this->getEntityManager()->getConnection()->fetchOne(
            sprintf(
                'UPDATE %s SET quantity = quantity + 1 WHERE user_id = :user AND tcg_card_id = :card RETURNING quantity',
                $this->table(),
            ),
            [
                'user' => $user->getId(),
                'card' => $card->getId(),
            ],
        );

        return \is_int($quantity) ? $quantity : 0;
    }

    public function decrease(User $user, TcgCard $card): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $parameters = [
            'user' => $user->getId(),
            'card' => $card->getId(),
        ];
        $quantity = $connection->fetchOne(
            sprintf(
                'UPDATE %s SET quantity = quantity - 1 WHERE user_id = :user AND tcg_card_id = :card AND quantity > 1'
                . ' RETURNING quantity',
                $this->table(),
            ),
            $parameters,
        );
        if (\is_int($quantity)) {
            return $quantity;
        }

        // Quantity 1 (or no row): the last copy leaves the collection
        $this->remove($user, $card);

        return 0;
    }

    public function remove(User $user, TcgCard $card): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            sprintf('DELETE FROM %s WHERE user_id = :user AND tcg_card_id = :card', $this->table()),
            [
                'user' => $user->getId(),
                'card' => $card->getId(),
            ],
        );
    }

    public function exportChunks(User $user, int $chunkSize = 500): iterable
    {
        $lastCardId = 0;
        do {
            $rows = $this->fetchExportChunk($user, $lastCardId, $chunkSize);
            if ($rows === []) {
                return;
            }
            $lastCardId = $rows[array_key_last($rows)]['card_id'];
            yield array_map($this->exportRow(...), $rows);
        } while (\count($rows) === $chunkSize);
    }

    public function findCardIdsByFindIds(array $findIds): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $cardIds = [];
        foreach (array_chunk(array_values(array_unique($findIds)), 2000) as $chunk) {
            $rows = $connection->fetchAllKeyValue(
                'SELECT find_id, id FROM tcg_card WHERE find_id IN (:ids)',
                [
                    'ids' => $chunk,
                ],
                [
                    'ids' => ArrayParameterType::STRING,
                ],
            );
            foreach ($rows as $findId => $cardId) {
                if (\is_numeric($cardId)) {
                    $cardIds[(string) $findId] = (int) $cardId;
                }
            }
        }

        return $cardIds;
    }

    public function setQuantities(User $user, array $entries): CollectionImportCounts
    {
        $created = 0;
        $updated = 0;
        $this->getEntityManager()->getConnection()->transactional(function (Connection $connection) use ($user, $entries, &$created, &$updated): void {
            foreach ($entries as $entry) {
                // No row comes back when the quantity is already the one in the file
                $inserted = $connection->fetchOne(
                    sprintf(
                        'INSERT INTO %1$s (user_id, tcg_card_id, quantity, added_at) VALUES (:user, :card, :quantity, :added)'
                        . ' ON CONFLICT (user_id, tcg_card_id) DO UPDATE SET quantity = EXCLUDED.quantity'
                        . ' WHERE %1$s.quantity <> EXCLUDED.quantity RETURNING (xmax = 0)::int',
                        $this->table(),
                    ),
                    [
                        'user' => $user->getId(),
                        'card' => $entry->cardId,
                        'quantity' => $entry->quantity,
                        'added' => ($entry->addedAt ?? $this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                    ],
                );
                if ($inserted === 1) {
                    ++$created;
                } elseif ($inserted === 0) {
                    ++$updated;
                }
            }
        });

        return new CollectionImportCounts($created, $updated, \count($entries) - $created - $updated);
    }

    public function findPage(User $user, CollectionFilter $filter, int $page, int $perPage): CollectionPage
    {
        $page = max(1, $page);

        $total = (int) $this->filteredQuery($user, $filter)
            ->select('COUNT(c.id)')
            ->getQuery()
            ->getSingleScalarResult();
        // A page past the end (for example after the last card of the last page was removed) shows the last page
        $page = min($page, max(1, (int) ceil($total / $perPage)));

        /** @var list<CollectionEntry> $entries */
        $entries = $this->filteredQuery($user, $filter)
            ->select('e', 'c')
            ->orderBy('c.name', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();

        return new CollectionPage($entries, $total, $page, $perPage);
    }

    public function totals(User $user): CollectionTotals
    {
        /** @var array{cards: int|string, copies: int|string|null} $row */
        $row = $this->createQueryBuilder('e')
            ->select('COUNT(e.quantity) AS cards', 'SUM(e.quantity) AS copies')
            ->where('e.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleResult();

        return new CollectionTotals((int) $row['cards'], (int) $row['copies']);
    }

    public function filterOptions(User $user): FilterOptions
    {
        /** @var list<array{setId: int, setName: string, setCode: string, gameId: int, gameName: string, language: string}> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('DISTINCT s.id AS setId', 's.name AS setName', 's.code AS setCode', 'g.id AS gameId', 'g.name AS gameName', 'g.language AS language')
            ->from(TcgSet::class, 's')
            ->join('s.tcgGame', 'g')
            ->join('s.cards', 'c')
            ->join(CollectionEntry::class, 'e', 'WITH', 'e.card = c AND e.user = :user')
            ->orderBy('g.name', 'ASC')
            ->addOrderBy('s.name', 'ASC')
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();

        $games = [];
        $sets = [];
        foreach ($rows as $row) {
            $games[$row['gameId']] = sprintf('%s (%s)', $row['gameName'], strtoupper($row['language']));
            $sets[$row['setId']] = sprintf('%s (%s)', $row['setName'], $row['setCode']);
        }

        /** @var list<\Stringable|string> $rarities */
        $rarities = $this->createQueryBuilder('e')
            ->select('DISTINCT c.rarity')
            ->join('e.card', 'c')
            ->where('e.user = :user')
            ->orderBy('c.rarity', 'ASC')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleColumnResult();

        return new FilterOptions($games, $sets, array_map(strval(...), $rarities));
    }

    public function quantityOf(User $user, TcgCard $card): int
    {
        $quantity = $this->getEntityManager()->getConnection()->fetchOne(
            sprintf('SELECT quantity FROM %s WHERE user_id = :user AND tcg_card_id = :card', $this->table()),
            [
                'user' => $user->getId(),
                'card' => $card->getId(),
            ],
        );

        return \is_int($quantity) ? $quantity : 0;
    }

    /**
     * One chunk of the export: a card can be in several sets, the one with the lowest id names it. Keyset pagination
     * on the card id keeps every chunk as cheap as the first.
     *
     * @return list<array{card_id: int, find_id: string, game: string|null, set_name: string|null, card_number: string, name: string, rarity: string, quantity: int|string, added_at: string}>
     */
    private function fetchExportChunk(User $user, int $afterCardId, int $limit): array
    {
        /** @var list<array{card_id: int, find_id: string, game: string|null, set_name: string|null, card_number: string, name: string, rarity: string, quantity: int|string, added_at: string}> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            sprintf(
                'SELECT e.tcg_card_id AS card_id, c.find_id, g.name AS game, s.name AS set_name, c.card_number, c.name,'
                . ' c.rarity, e.quantity, e.added_at FROM %s e JOIN tcg_card c ON c.id = e.tcg_card_id'
                . ' LEFT JOIN LATERAL (SELECT ts.name, ts.tcg_game_id FROM tcg_set_tcg_card sc'
                . ' JOIN tcg_set ts ON ts.id = sc.tcg_set_id WHERE sc.tcg_card_id = c.id ORDER BY ts.id LIMIT 1) s ON TRUE'
                . ' LEFT JOIN tcg_game g ON g.id = s.tcg_game_id'
                . ' WHERE e.user_id = :user AND e.tcg_card_id > :after ORDER BY e.tcg_card_id LIMIT :limit',
                $this->table(),
            ),
            [
                'user' => $user->getId(),
                'after' => $afterCardId,
                'limit' => $limit,
            ],
        );

        return $rows;
    }

    /**
     * @param array{find_id: string, game: string|null, set_name: string|null, card_number: string, name: string, rarity: string, quantity: int|string, added_at: string} $row
     */
    private function exportRow(array $row): CollectionExportRow
    {
        return new CollectionExportRow(
            $row['find_id'],
            $row['game'] ?? '',
            $row['set_name'] ?? '',
            $row['card_number'],
            $row['name'],
            $row['rarity'],
            (int) $row['quantity'],
            new \DateTimeImmutable($row['added_at'], new \DateTimeZone('UTC')),
        );
    }

    private function filteredQuery(User $user, CollectionFilter $filter): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->join('e.card', 'c')
            ->where('e.user = :user')
            ->setParameter('user', $user);

        if ($filter->query !== '') {
            // LIKE metacharacters in the search text match literally (backslash is PostgreSQL's default escape)
            $needle = '%' . addcslashes(mb_strtolower($filter->query), '%_\\') . '%';
            $queryBuilder
                ->andWhere('LOWER(c.name) LIKE :needle OR LOWER(c.cardNumber) LIKE :needle')
                ->setParameter('needle', $needle);
        }

        if ($filter->rarity !== null) {
            $queryBuilder->andWhere('c.rarity = :rarity')->setParameter('rarity', $filter->rarity);
        }

        $this->restrictToSet($queryBuilder, $filter);

        return $queryBuilder;
    }

    private function restrictToSet(QueryBuilder $queryBuilder, CollectionFilter $filter): void
    {
        if ($filter->setId === null && $filter->gameId === null) {
            return;
        }

        // A card can be listed in several sets, so a subquery (not a join) keeps every entry exactly once
        $conditions = ['sc.id = c.id'];
        if ($filter->setId !== null) {
            $conditions[] = 's.id = :setId';
            $queryBuilder->setParameter('setId', $filter->setId);
        }
        if ($filter->gameId !== null) {
            $conditions[] = 's.tcgGame = :gameId';
            $queryBuilder->setParameter('gameId', $filter->gameId);
        }

        $queryBuilder->andWhere(sprintf(
            'EXISTS (SELECT 1 FROM %s s JOIN s.cards sc WHERE %s)',
            TcgSet::class,
            implode(' AND ', $conditions),
        ));
    }

    private function table(): string
    {
        return $this->getClassMetadata()->getTableName();
    }
}
