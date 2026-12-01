<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Doctrine;

use App\Shared\TcgCard\ValueObject\CardNumber;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

final class CardNumberType extends StringType
{
    public const string NAME = 'card_number';

    public function getName(): string
    {
        return self::NAME;
    }

    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?CardNumber
    {
        if (! \is_string($value) || $value === '') {
            return null;
        }

        return new CardNumber($value);
    }

    #[\Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof CardNumber) {
            return $value->value();
        }

        if (\is_string($value)) {
            return $value;
        }

        return null;
    }
}
