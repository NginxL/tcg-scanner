<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Repository;

use App\Shared\TcgCard\Entity\TcgGame;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TcgGame>
 */
class TcgGameRepository extends ServiceEntityRepository implements TcgGameRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TcgGame::class);
    }

    public function createOrGet(string $name, string $language, string $logo): TcgGame
    {
        $game = $this->findOneBy([
            'name' => $name,
            'language' => $language,
        ]);

        if ($game instanceof TcgGame) {
            return $game;
        }

        $game = (new TcgGame())
            ->setName($name)
            ->setLanguage($language)
            ->setLogo($logo)
        ;

        $this->getEntityManager()->persist($game);

        return $game;
    }
}
