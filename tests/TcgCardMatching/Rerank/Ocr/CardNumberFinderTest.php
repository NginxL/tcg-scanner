<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank\Ocr;

use App\TcgCardMatching\Rerank\Ocr\CardNumberFinder;
use App\TcgCardMatching\Rerank\RerankCandidate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CardNumberFinder::class)]
#[UsesClass(RerankCandidate::class)]
final class CardNumberFinderTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function texts(): iterable
    {
        yield 'the number with its rarity' => ["Sample Card A\nSMP/S01-023 R\n", ['SMP/S01-023 R']];
        yield 'the number alone' => ['SMP/S01-023', ['SMP/S01-023 R']];
        yield 'lower case and spaces' => ['smp / s01 - 023  r', ['SMP/S01-023 R']];
        yield 'a zero read as the letter O' => ['SMP/SO1-023 R', ['SMP/S01-023 R']];
        yield 'the letter O read as a zero' => ['SA0/S47-001', ['SAO/S47-001 RR']];
        yield 'a one read as the letter I or l' => ['SMP/S0l-O23', ['SMP/S01-023 R']];
        yield 'a separator read as another character' => ['SMPIS01-023 R', ['SMP/S01-023 R']];
        yield 'a separator read as two characters' => ['SMP;|S01-023', ['SMP/S01-023 R']];
        yield 'a separator that is missing' => ['SMPS01023 R', ['SMP/S01-023 R']];
        yield 'noise around the number' => ['=|\\ \'SMP/S01-023 R_ ~', ['SMP/S01-023 R']];
        yield 'no number in the text' => ["Sample Card A\nA made-up effect text", []];
        yield 'another number' => ['SMP/S01-099 R', []];
        yield 'an empty text' => ['', []];
        yield 'a longer number that starts the same' => ['SMP/S01-0234', []];
        yield 'two different candidate numbers' => ["SMP/S01-023 R\nSMP/S02-001 R", ['SMP/S01-023 R', 'SMP/S02-001 R']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('texts')]
    public function testFindsTheCandidatesWhoseNumberIsInTheText(string $text, array $expected): void
    {
        $found = new CardNumberFinder()->find($text, $this->candidates(['SMP/S01-023 R', 'SAO/S47-001 RR', 'SMP/S02-001 R', 'SMP/S01-024 R']));

        self::assertSame($expected, $found);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function prefixedNumbers(): iterable
    {
        yield 'a rarity that starts with S' => ['ALL/S127-073S SR', ['ALL/S127-073S SR']];
        yield 'the longer number with a rarity that starts with S' => ['ALL/S127-073SSP SSP', ['ALL/S127-073SSP SSP']];
        yield 'a cut-off text is undecided' => ['ALL/S127-073S', []];
        yield 'the number at the end of the text is undecided' => ["Sample\nALL/S127-073S", []];
        yield 'its own rarity after a separator' => ['ALL/S127-073S-SR', ['ALL/S127-073S SR']];
        yield 'another rarity is undecided' => ['ALL/S127-073S OR', []];
        yield 'the longer number with one letter dropped is undecided' => ['CHR ALLS 127-07 3Sep-cep-', []];
        yield 'the longer number with its rarity misread is undecided' => ['ALL/S127-073SP SSP', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('prefixedNumbers')]
    public function testANumberThatStartsAnotherCandidateNumberIsOnlyPickedWhenItsOwnRarityFollows(string $text, array $expected): void
    {
        $found = new CardNumberFinder()->find($text, $this->candidates(['ALL/S127-073S SR', 'ALL/S127-073SSP SSP']));

        self::assertSame($expected, $found);
    }

    public function testACutOffNumberWithoutALongerCandidateStillPicks(): void
    {
        self::assertSame(['ALL/S127-073S SR'], new CardNumberFinder()->find('ALL/S127-073S', $this->candidates(['ALL/S127-073S SR', 'ALL/S127-099 R'])));
    }

    public function testARarityStartingWithAFoldedLetterDoesNotHideTheNumber(): void
    {
        self::assertSame(['SMP/S01-023 SR'], new CardNumberFinder()->find('SMP/S01-023 SR', $this->candidates(['SMP/S01-023 SR'])));
        self::assertSame(['SMP/S01-023 OR'], new CardNumberFinder()->find('SMP/S01-023 OR', $this->candidates(['SMP/S01-023 OR'])));
    }

    public function testTwoPrintingsOfTheSameNumberAreBothFoundSoTheAnswerIsNotUnique(): void
    {
        $found = new CardNumberFinder()->find('SMP/S01-023 R', $this->candidates(['SMP/S01-023 R', 'SMP/S01-023 SR']));

        self::assertSame(['SMP/S01-023 R', 'SMP/S01-023 SR'], $found);
    }

    public function testANumberThatOnlyOccursInsideTheLongerNumberOfAnotherCandidateDoesNotCount(): void
    {
        $found = new CardNumberFinder()->find('ASMP/S01-023 R', $this->candidates(['SMP/S01-023 R', 'ASMP/S01-023 R']));

        self::assertSame(['ASMP/S01-023 R'], $found);
    }

    public function testNumbersThatAreTooShortAreNotLookedFor(): void
    {
        $found = new CardNumberFinder()->find('A1 B2 A1-2 R', $this->candidates(['A1-2 R', 'B2 R']));

        self::assertSame([], $found);
    }

    public function testACandidateWithoutRarityIsLookedForByItsWholeFindId(): void
    {
        $found = new CardNumberFinder()->find('SMP/S01-023', $this->candidates(['SMP/S01-023']));

        self::assertSame(['SMP/S01-023'], $found);
    }

    public function testTheCardNumberIsTheFindIdWithoutItsRarity(): void
    {
        self::assertSame('ABC/W12-345', CardNumberFinder::cardNumber('ABC/W12-345 R'));
        self::assertSame('ABC/W12-345', CardNumberFinder::cardNumber('ABC/W12-345'));
        self::assertSame('ABC/W12-345', CardNumberFinder::cardNumber(' ABC/W12-345  RRR '));
    }

    /**
     * @param list<string> $findIds
     *
     * @return list<RerankCandidate>
     */
    private function candidates(array $findIds): array
    {
        return array_map(static fn (string $findId): RerankCandidate => new RerankCandidate($findId, 'Sample Card', null, 0.9), $findIds);
    }
}
