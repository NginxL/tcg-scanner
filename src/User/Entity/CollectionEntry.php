<?php

declare(strict_types=1);

namespace App\User\Entity;

use App\Shared\TcgCard\Entity\TcgCard;
use App\User\Repository\CollectionEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One card in a user's collection and how many copies of it the user owns. The table keeps the name of the former
 * many-to-many join table (user_tcg_card); the primary key is still (user_id, tcg_card_id).
 *
 * Rows are written through CollectionEntryRepositoryInterface (atomic SQL), never through the unit of work, so two
 * requests that add the same card at the same time cannot lose a copy.
 */
#[ORM\Entity(repositoryClass: CollectionEntryRepository::class, readOnly: true)]
#[ORM\Table(name: 'user_tcg_card')]
class CollectionEntry
{
    #[ORM\Column(type: Types::INTEGER)]
    private int $quantity;

    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: TcgCard::class)]
        #[ORM\JoinColumn(name: 'tcg_card_id', nullable: false, onDelete: 'CASCADE')]
        private TcgCard $card,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $addedAt,
        int $quantity = 1
    ) {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('The quantity of a collection entry must be at least 1.');
        }
        $this->quantity = $quantity;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getCard(): TcgCard
    {
        return $this->card;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    /**
     * UTC.
     */
    public function getAddedAt(): \DateTimeImmutable
    {
        return $this->addedAt;
    }
}
