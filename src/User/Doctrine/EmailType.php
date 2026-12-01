<?php

declare(strict_types=1);

namespace App\User\Doctrine;

use App\User\ValueObject\Email;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

final class EmailType extends StringType
{
    public const string NAME = 'email';

    public function getName(): string
    {
        return self::NAME;
    }

    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?Email
    {
        if (! \is_string($value) || $value === '') {
            return null;
        }

        return new Email($value);
    }

    #[\Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof Email) {
            return $value->value();
        }

        // Lookups by a plain string (findOneBy, the user provider) match the normalised, stored form
        if (\is_string($value)) {
            return Email::normalize($value);
        }

        return null;
    }
}
