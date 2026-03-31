<?php

declare(strict_types=1);

namespace App\User\ValueObject;

final readonly class Email implements \Stringable
{
    /**
     * @var non-empty-string
     */
    private string $value;

    public function __construct(
        string $value,
    ) {
        if ($value === '' || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException(sprintf('Invalid email address: "%s".', $value));
        }

        $this->value = $value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * @return non-empty-string
     */
    public function value(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
