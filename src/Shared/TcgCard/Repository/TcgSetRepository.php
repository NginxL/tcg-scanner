<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Repository;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TcgSet>
 */
class TcgSetRepository extends ServiceEntityRepository implements TcgSetRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TcgSet::class);
    }

    public function createOrGet(TcgGame $tcgGame, string $name, string $code): TcgSet
    {
        // Per game: the same set name and code in another game (or in another language of the game) is another set
        $set = $this->findOneBy([
            'tcgGame' => $tcgGame,
            'name' => $name,
            'code' => $code,
        ]);

        if ($set instanceof TcgSet) {
            return $set;
        }

        $set = new TcgSet()
            ->setName($name)
            ->setCode($code)
            ->setTcgGame($tcgGame)
        ;

        $this->getEntityManager()->persist($set);

        return $set;
    }

    #[\Override]
    public function findByCard(TcgCard $card): array
    {
        /** @var list<TcgSet> $sets */
        $sets = $this->createQueryBuilder('s')
            ->select('s', 'g')
            ->join('s.tcgGame', 'g')
            ->join('s.cards', 'c')
            ->where('c = :card')
            ->setParameter('card', $card)
            ->orderBy('g.name', 'ASC')
            ->addOrderBy('s.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $sets;
    }
}
