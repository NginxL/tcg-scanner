<?php

namespace App\Shared\TcgCard\Repository;

use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TcgSet>
 */
class TcgSetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TcgSet::class);
    }

    //    /**
    //     * @return TcgSet[] Returns an array of TcgSet objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('t')
    //            ->andWhere('t.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('t.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?TcgSet
    //    {
    //        return $this->createQueryBuilder('t')
    //            ->andWhere('t.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
    public function createOrGet(TcgGame $tcgGame, string $name, string $code): TcgSet
    {
        $set = $this->findOneBy(['name' => $name, 'code' => $code]);

        if ($set instanceof TcgSet) {
            return $set;
        }

        $set = (new TcgSet())
            ->setName($name)
            ->setCode($code)
            ->setTcgGame($tcgGame)
        ;

        $this->getEntityManager()->persist($set);
        $this->getEntityManager()->flush();

        return $set;
    }
}
