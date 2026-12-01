<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Doctrine;

use App\Shared\TcgCard\ValueObject\Rarity;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

final class RarityType extends StringType
{
    public const string NAME = 'rarity';

    public function getName(): string
    {
        return self::NAME;
    }

    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?Rarity
    {
        if (! \is_string($value) || $value === '') {
            return null;
        }

        return new Rarity($value);
    }

    #[\Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof Rarity) {
            return $value->value();
        }

        if (\is_string($value)) {
            return $value;
        }

        return null;
    }
}
