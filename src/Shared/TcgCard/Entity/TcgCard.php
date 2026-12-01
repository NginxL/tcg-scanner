<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Entity;

use App\Shared\TcgCard\Repository\TcgCardRepository;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\FindId;
use App\Shared\TcgCard\ValueObject\Rarity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: TcgCardRepository::class)]
#[ORM\UniqueConstraint(name: 'unique_card', columns: ['card_number', 'rarity'])]
class TcgCard
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'find_id', length: 255)]
    private ?FindId $findId = null;

    #[ORM\Column(length: 255)]
    private string $name = '';

    #[ORM\Column(type: 'card_number', length: 255)]
    private ?CardNumber $cardNumber = null;

    #[ORM\Column(type: 'rarity', length: 255)]
    private ?Rarity $rarity = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?float $confidenceOverall = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?float $confidenceCardNumber = null;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: 'json')]
    private array $potentialErrors = [];

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: 'json')]
    private array $llmData = [];

    #[ORM\Column(length: 255)]
    private string $image = '';

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $setCode = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $language = null;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: 'json')]
    private array $sourceData = [];

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getCardNumber(): ?CardNumber
    {
        return $this->cardNumber;
    }

    public function setCardNumber(CardNumber $cardNumber): static
    {
        $this->cardNumber = $cardNumber;
        $this->recomputeFindId();

        return $this;
    }

    public function getRarity(): ?Rarity
    {
        return $this->rarity;
    }

    public function setRarity(Rarity $rarity): static
    {
        $this->rarity = $rarity;
        $this->recomputeFindId();

        return $this;
    }

    public function getConfidenceOverall(): ?float
    {
        return $this->confidenceOverall;
    }

    public function setConfidenceOverall(float $confidenceOverall): static
    {
        $this->confidenceOverall = $confidenceOverall;

        return $this;
    }

    public function getConfidenceCardNumber(): ?float
    {
        return $this->confidenceCardNumber;
    }

    public function setConfidenceCardNumber(float $confidenceCardNumber): static
    {
        $this->confidenceCardNumber = $confidenceCardNumber;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getPotentialErrors(): array
    {
        return $this->potentialErrors;
    }

    /**
     * @param list<string> $potentialErrors
     */
    public function setPotentialErrors(array $potentialErrors): static
    {
        $this->potentialErrors = $potentialErrors;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getLlmData(): array
    {
        return $this->llmData;
    }

    /**
     * @param array<string, mixed> $llmData
     */
    public function setLlmData(array $llmData): self
    {
        $this->llmData = $llmData;

        return $this;
    }

    public function getFindId(): ?FindId
    {
        return $this->findId;
    }

    public function getImage(): ?string
    {
        return $this->image;
    }

    public function setImage(string $image): static
    {
        $this->image = $image;

        return $this;
    }

    public function getSetCode(): ?string
    {
        return $this->setCode;
    }

    public function setSetCode(string $setCode): static
    {
        $this->setCode = $setCode;

        return $this;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    public function setLanguage(string $language): static
    {
        $this->language = $language;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSourceData(): array
    {
        return $this->sourceData;
    }

    /**
     * @param array<string, mixed> $sourceData
     */
    public function setSourceData(array $sourceData): self
    {
        $this->sourceData = $sourceData;

        return $this;
    }

    private function recomputeFindId(): void
    {
        if ($this->cardNumber instanceof CardNumber && $this->rarity instanceof Rarity) {
            $this->findId = FindId::fromCardNumberAndRarity($this->cardNumber, $this->rarity);
        }
    }
}
