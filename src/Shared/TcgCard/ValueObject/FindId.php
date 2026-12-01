<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\ValueObject;

final readonly class FindId implements \Stringable
{
    public function __construct(
        private string $value,
    ) {
        if ($this->value === '') {
            throw new \InvalidArgumentException('FindId must not be empty.');
        }
    }

    public function __toString(): string
    {
        return $this->value;
    }

    public static function fromCardNumberAndRarity(CardNumber $cardNumber, Rarity $rarity): self
    {
        return new self($cardNumber->value() . ' ' . $rarity->value());
    }

    public function value(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
