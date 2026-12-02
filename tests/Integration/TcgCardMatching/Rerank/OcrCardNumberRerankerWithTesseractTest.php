<?php

declare(strict_types=1);

namespace App\Tests\Integration\TcgCardMatching\Rerank;

use App\TcgCardMatching\Rerank\Ocr\CardNumberFinder;
use App\TcgCardMatching\Rerank\Ocr\OcrCardNumberReranker;
use App\TcgCardMatching\Rerank\Ocr\OcrView;
use App\TcgCardMatching\Rerank\Ocr\PhotoViews;
use App\TcgCardMatching\Rerank\Ocr\TesseractReader;
use App\TcgCardMatching\Rerank\RerankCandidate;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\Tests\Support\CardNumberPhoto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Reads generated photos (a card-like rectangle on a table, a made-up name, the number at the bottom left; no card
 * artwork) with the real tesseract of the php image. The smallest capital height that is still read is 6 pixels in a
 * 800 x 1000 photo (0.6 % of its height), at a tilt of up to 5 degrees either way; see docs/recognition-evaluation.md.
 */
#[CoversClass(OcrCardNumberReranker::class)]
#[CoversClass(TesseractReader::class)]
#[UsesClass(PhotoViews::class)]
#[UsesClass(CardNumberFinder::class)]
#[UsesClass(OcrView::class)]
#[UsesClass(RerankCandidate::class)]
#[UsesClass(RerankVerdict::class)]
final class OcrCardNumberRerankerWithTesseractTest extends TestCase
{
    private const string NUMBER = 'SMP/S01-023';

    protected function setUp(): void
    {
        self::assertTrue(CardNumberPhoto::fontAvailable(), 'the php image needs GD with FreeType and the DejaVu fonts (installed with tesseract-ocr)');
    }

    /**
     * @return iterable<string, array{int, float}>
     */
    public static function photos(): iterable
    {
        foreach ([6, 7, 8, 10, 14, 20, 28] as $height) {
            foreach ([0.0, 3.0, -3.0, 5.0, -5.0] as $tilt) {
                yield \sprintf('capitals %d px high, tilted %+.0f degrees', $height, $tilt) => [$height, $tilt];
            }
        }
    }

    #[DataProvider('photos')]
    public function testReadsTheNumberAtTheSmallestSizesAndTilts(int $height, float $tilt): void
    {
        $verdict = $this->reranker()->rerank(CardNumberPhoto::jpeg(self::NUMBER . ' R', $height, $tilt), $this->candidates());

        self::assertSame('SMP/S01-023 R', $verdict->pickedFindId, $verdict->detail);
        self::assertSame('ocr', $verdict->source);
    }

    public function testNeverPicksAnotherCandidateWhenTheNumberIsNotAmongThem(): void
    {
        $verdict = $this->reranker()->rerank(CardNumberPhoto::jpeg('SMP/S09-777 R', 14), $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertSame('No candidate number found in the text', $verdict->detail);
    }

    public function testAPhotoWithoutANumberIsUndecidedWithinTheTimeout(): void
    {
        $started = microtime(true);

        $verdict = $this->reranker()->rerank(CardNumberPhoto::jpeg('', 14), $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertLessThan(3.0, microtime(true) - $started, 'all four views of a photo that has no number stay inside MATCH_OCR_TIMEOUT');
    }

    public function testTellsTwoCandidatesApartThatDifferInOneCharacter(): void
    {
        $verdict = $this->reranker()->rerank(CardNumberPhoto::jpeg('SMP/S01-024 R', 14), $this->candidates());

        self::assertSame('SMP/S01-024 R', $verdict->pickedFindId);
    }

    public function testAnUnreadablePhotoIsUndecided(): void
    {
        $verdict = $this->reranker()->rerank('garbage', $this->candidates());

        self::assertNull($verdict->pickedFindId);
    }

    private function reranker(): OcrCardNumberReranker
    {
        return new OcrCardNumberReranker(new PhotoViews(), new TesseractReader(), new CardNumberFinder(), new NullLogger(), 3.0);
    }

    /**
     * @return list<RerankCandidate>
     */
    private function candidates(): array
    {
        return array_map(static fn (string $findId): RerankCandidate => new RerankCandidate($findId, 'Sample Card', null, 0.9), ['SMP/S01-024 R', 'SMP/S02-023 R', 'SMP/S01-023 R', 'SMP/S01-230 R']);
    }
}
