<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Entity;

use App\Shared\TcgCard\Repository\TcgSetRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: TcgSetRepository::class)]
class TcgSet
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $name = '';

    #[ORM\Column(length: 255)]
    private string $code = '';

    /**
     * @var Collection<int, TcgCard>
     */
    #[ORM\ManyToMany(targetEntity: TcgCard::class, fetch: 'EXTRA_LAZY')]
    private Collection $cards;

    #[ORM\ManyToOne(inversedBy: 'sets')]
    #[ORM\JoinColumn(nullable: false)]
    private TcgGame $tcgGame; // @phpstan-ignore property.uninitialized (Set via setTcgGame() before persist; Doctrine hydrates existing)

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $previewImage = null;

    public function __construct()
    {
        $this->cards = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function setCode(string $code): static
    {
        $this->code = $code;

        return $this;
    }

    /**
     * @return Collection<int, TcgCard>
     */
    public function getCards(): Collection
    {
        return $this->cards;
    }

    public function addCard(TcgCard $card): static
    {
        if (! $this->cards->contains($card)) {
            $this->cards->add($card);
        }

        return $this;
    }

    public function hasCardWithFindId(TcgCard $card): bool
    {
        $cardFindId = $card->getFindId();
        if (! $cardFindId instanceof \App\Shared\TcgCard\ValueObject\FindId) {
            return false;
        }

        return $this->cards->exists(static function (int $key, TcgCard $existingCard) use ($cardFindId): bool {
            $existingFindId = $existingCard->getFindId();

            return $existingFindId instanceof \App\Shared\TcgCard\ValueObject\FindId && $cardFindId->equals($existingFindId);
        });
    }

    public function removeCard(TcgCard $card): static
    {
        $this->cards->removeElement($card);

        return $this;
    }

    public function getTcgGame(): TcgGame
    {
        return $this->tcgGame;
    }

    public function setTcgGame(TcgGame $tcgGame): static
    {
        $this->tcgGame = $tcgGame;

        return $this;
    }

    public function getPreviewImage(): ?string
    {
        return $this->previewImage;
    }

    public function setPreviewImage(string $previewImage): static
    {
        $this->previewImage = $previewImage;

        return $this;
    }
}
