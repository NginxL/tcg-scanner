<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank;

use App\TcgCardMatching\Exception\InvalidMatchSettingsException;
use App\TcgCardMatching\Rerank\RerankSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RerankSettings::class)]
#[UsesClass(InvalidMatchSettingsException::class)]
final class RerankSettingsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function validLists(): iterable
    {
        yield 'none' => ['none', []];
        yield 'nothing' => ['', []];
        yield 'blanks' => ['  ', []];
        yield 'one' => ['ocr', ['ocr']];
        yield 'one, other case and blanks' => [' OCR ', ['ocr']];
        yield 'the llm' => ['llm', ['llm']];
        yield 'a list keeps its order' => ['llm,ocr', ['llm', 'ocr']];
        yield 'a list with blanks' => ['ocr , llm', ['ocr', 'llm']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('validLists')]
    public function testParsesTheNamesInOrder(string $value, array $expected): void
    {
        $settings = new RerankSettings($value);

        self::assertSame($expected, $settings->rerankers);
        self::assertSame($expected !== [], $settings->enabled());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLists(): iterable
    {
        yield 'unknown' => ['vision'];
        yield 'unknown in a list' => ['ocr,vision'];
        yield 'repeated' => ['ocr,ocr'];
        yield 'none in a list' => ['none,ocr'];
    }

    #[DataProvider('invalidLists')]
    public function testRefusesAnythingElseAndNamesTheVariable(string $value): void
    {
        $this->expectException(InvalidMatchSettingsException::class);
        $this->expectExceptionMessage('MATCH_RERANKER is "' . $value . '"');

        new RerankSettings($value);
    }

    public function testTheDefaultsAreNoSecondOpinionSavedOnPickAndThreeSeconds(): void
    {
        $settings = new RerankSettings();

        self::assertSame([], $settings->rerankers);
        self::assertTrue($settings->autoSave);
        self::assertSame(3.0, $settings->ocrTimeout);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function badTimeouts(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-1.0];
        yield 'too long' => [30.5];
        yield 'not a number' => [\NAN];
    }

    #[DataProvider('badTimeouts')]
    public function testTheTimeoutMustBeAboveZeroAndAtMostThirtySeconds(float $timeout): void
    {
        $this->expectException(InvalidMatchSettingsException::class);
        $this->expectExceptionMessage('MATCH_OCR_TIMEOUT');

        new RerankSettings('ocr', true, $timeout);
    }

    public function testThirtySecondsIsStillAllowed(): void
    {
        self::assertSame(30.0, new RerankSettings('ocr', true, 30.0)->ocrTimeout);
    }

    public function testTheOptionNameIsUsedInTheMessage(): void
    {
        $this->expectExceptionMessage('--reranker is "bogus"');

        RerankSettings::parse('bogus', '--reranker');
    }
}
