<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Doctrine;

use App\Shared\TcgCard\ValueObject\FindId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

final class FindIdType extends StringType
{
    public const string NAME = 'find_id';

    public function getName(): string
    {
        return self::NAME;
    }

    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?FindId
    {
        if (! \is_string($value) || $value === '') {
            return null;
        }

        return new FindId($value);
    }

    #[\Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof FindId) {
            return $value->value();
        }

        if (\is_string($value)) {
            return $value;
        }

        return null;
    }
}
