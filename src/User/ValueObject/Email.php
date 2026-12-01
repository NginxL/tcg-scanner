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
        $normalized = self::normalize($value);
        if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException(sprintf('Invalid email address: "%s".', $value));
        }

        $this->value = $normalized;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * Addresses are stored trimmed and lower-cased, so "Foo@Example.com" and "foo@example.com" are one account.
     */
    public static function normalize(string $value): string
    {
        return mb_strtolower(trim($value));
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
