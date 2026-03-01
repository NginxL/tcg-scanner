<?php

namespace App\Import\MarketPrice\Entity;

use App\Shared\TcgCard\Entity\TcgCard;
use Doctrine\ORM\Mapping as ORM;
use Money\Currency;
use Money\Money;

#[ORM\Entity]
class TcgCardPriceLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: TcgCard::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?TcgCard $tcgCard = null;

    #[ORM\Column]
    private null|int $priceAmount = null;

    #[ORM\Column(length: 64)]
    private null|string $priceCurrency = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTcgCard(): ?TcgCard
    {
        return $this->tcgCard;
    }

    public function setTcgCard(?TcgCard $tcgCard): static
    {
        $this->tcgCard = $tcgCard;

        return $this;
    }

    public function getPrice(): ?Money
    {
        if (!$this->priceCurrency) {
            return null;
        }
        if (!$this->priceAmount) {
            return new Money(0, new Currency($this->priceCurrency));
        }
        return new Money($this->priceAmount, new Currency($this->priceCurrency));
    }

    public function setPrice(Money $price): self
    {
        $this->priceAmount = $price->getAmount();
        $this->priceCurrency = $price->getCurrency()->getCode();

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }
}
