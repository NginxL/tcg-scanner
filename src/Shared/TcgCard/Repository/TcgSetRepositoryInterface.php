<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Repository;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgSet;

interface TcgSetRepositoryInterface
{
    /**
     * The sets a card is listed in, each with its game, ordered by game and set name.
     *
     * @return list<TcgSet>
     */
    public function findByCard(TcgCard $card): array;
}
