<?php

declare(strict_types=1);

namespace App\Tests\Import\Exception;

use App\Import\Exception\ImportFailedException;
use App\Import\Exception\InvalidCardDataException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ImportFailedException::class)]
#[CoversClass(InvalidCardDataException::class)]
final class ImportExceptionsTest extends TestCase
{
    public function testImportFailedExceptionKeepsMessageAndCause(): void
    {
        $cause = new \LogicException('disk gone');

        $exception = ImportFailedException::fromPrevious('Import failed', $cause);

        self::assertSame('Import failed', $exception->getMessage());
        self::assertSame($cause, $exception->getPrevious());
        self::assertSame(0, $exception->getCode());
    }

    public function testInvalidCardDataExceptionKeepsMessageAndCause(): void
    {
        $cause = new \JsonException('Syntax error');

        $exception = InvalidCardDataException::fromPrevious('Bad card data', $cause);

        self::assertSame('Bad card data', $exception->getMessage());
        self::assertSame($cause, $exception->getPrevious());
        self::assertSame(0, $exception->getCode());
    }
}
