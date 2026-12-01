<?php

declare(strict_types=1);

namespace App\User\Repository;

use App\Shared\TcgCard\Entity\TcgCard;
use App\User\Collection\CollectionFilter;
use App\User\Collection\CollectionPage;
use App\User\Collection\CollectionTotals;
use App\User\Collection\FilterOptions;
use App\User\Entity\User;

interface CollectionEntryRepositoryInterface
{
    /**
     * Adds a copy of the card: creates the entry with quantity 1 or increases the quantity by one. Atomic.
     *
     * @return int the quantity after the change
     */
    public function add(User $user, TcgCard $card): int;

    /**
     * Adds one copy of a card the user already owns. Changes nothing for a card that is not in the collection.
     *
     * @return int the quantity after the change, 0 if the user does not own the card
     */
    public function increase(User $user, TcgCard $card): int;

    /**
     * Removes one copy; the last copy removes the card from the collection. Changes nothing for a card that is not in
     * the collection.
     *
     * @return int the quantity after the change, 0 if the card is not (or no longer) in the collection
     */
    public function decrease(User $user, TcgCard $card): int;

    /**
     * Removes the card with all its copies.
     */
    public function remove(User $user, TcgCard $card): void;

    public function findPage(User $user, CollectionFilter $filter, int $page, int $perPage): CollectionPage;

    public function totals(User $user): CollectionTotals;

    public function filterOptions(User $user): FilterOptions;

    /**
     * The number of copies the user owns of the card, 0 if the card is not in the collection.
     */
    public function quantityOf(User $user, TcgCard $card): int;
}
