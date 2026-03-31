<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Repository;

use App\Shared\TcgCard\Entity\TcgCard;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TcgCard>
 */
class TcgCardRepository extends ServiceEntityRepository implements TcgCardRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TcgCard::class);
    }

    public function create(TcgCard $tcgCard): void
    {
        $this->getEntityManager()->persist($tcgCard);
    }
}
