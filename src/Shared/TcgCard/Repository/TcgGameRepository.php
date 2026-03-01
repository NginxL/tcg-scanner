<?php

namespace App\Shared\TcgCard\Repository;

use App\Shared\TcgCard\Entity\TcgGame;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TcgGame>
 */
class TcgGameRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TcgGame::class);
    }

    //    /**
    //     * @return TcgGame[] Returns an array of TcgGame objects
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

    //    public function findOneBySomeField($value): ?TcgGame
    //    {
    //        return $this->createQueryBuilder('t')
    //            ->andWhere('t.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
    public function createOrGet(string $name, string $language, string $logo): TcgGame
    {
        $game = $this->findOneBy(['name' => $name, 'language' => $language]);

        if ($game instanceof TcgGame) {
            return $game;
        }

        $game = (new TcgGame())
            ->setName($name)
            ->setLanguage($language)
            ->setLogo($logo)
        ;

        $this->getEntityManager()->persist($game);
        $this->getEntityManager()->flush();

        return $game;
    }
}
