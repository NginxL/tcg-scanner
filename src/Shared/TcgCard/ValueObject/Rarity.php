<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\ValueObject;

final readonly class Rarity implements \Stringable
{
    public function __construct(
        private string $value,
    ) {
        if ($this->value === '') {
            throw new \InvalidArgumentException('Rarity must not be empty.');
        }
    }

    public function __toString(): string
    {
        return $this->value;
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
