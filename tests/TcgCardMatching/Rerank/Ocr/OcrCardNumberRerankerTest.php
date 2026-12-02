<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank\Ocr;

use App\TcgCardMatching\Rerank\Ocr\CardNumberFinder;
use App\TcgCardMatching\Rerank\Ocr\Exception\OcrFailedException;
use App\TcgCardMatching\Rerank\Ocr\OcrCardNumberReranker;
use App\TcgCardMatching\Rerank\Ocr\OcrView;
use App\TcgCardMatching\Rerank\Ocr\PhotoViews;
use App\TcgCardMatching\Rerank\Ocr\TesseractReader;
use App\TcgCardMatching\Rerank\RerankCandidate;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\Tests\Stub\RecordingLogger;
use App\Tests\Support\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The reranker with a stand-in for the tesseract program (a shell script that prints a fixed text), so that what it
 * does with the text, the views, the time and failures is tested without OCR. The real program is in
 * OcrCardNumberRerankerWithTesseractTest.
 */
#[CoversClass(OcrCardNumberReranker::class)]
#[CoversClass(TesseractReader::class)]
#[UsesClass(OcrFailedException::class)]
#[UsesClass(OcrView::class)]
#[UsesClass(PhotoViews::class)]
#[UsesClass(CardNumberFinder::class)]
#[UsesClass(RerankCandidate::class)]
#[UsesClass(RerankVerdict::class)]
final class OcrCardNumberRerankerTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ocr-reranker-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testPicksTheCandidateWhoseNumberIsInTheText(): void
    {
        $verdict = $this->reranker($this->program("printf 'Sample Card A\\nSMP/S01-023 R\\n'"))->rerank(TestImages::jpeg(200, 280), $this->candidates());

        self::assertSame('SMP/S01-023 R', $verdict->pickedFindId);
        self::assertSame('ocr', $verdict->source);
        self::assertSame('number read in: whole photo', $verdict->detail);
    }

    public function testNoCandidateNumberInTheTextIsUndecidedAndEveryViewIsRead(): void
    {
        $log = $this->directory . '/calls';
        $verdict = $this->reranker($this->program("echo x >> {$log}; echo 'nothing useful'"))->rerank(TestImages::jpeg(200, 280), $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertSame('No candidate number found in the text', $verdict->detail);
        self::assertSame(4, $this->runs($log), 'the whole photo and three enlarged crops');
    }

    public function testStopsReadingAtTheFirstViewThatHasANumber(): void
    {
        $log = $this->directory . '/calls';

        $this->reranker($this->program("echo x >> {$log}; echo 'SMP/S01-023 R'"))->rerank(TestImages::jpeg(200, 280), $this->candidates());

        self::assertSame(1, $this->runs($log));
    }

    public function testSeveralCandidateNumbersAreUndecided(): void
    {
        $verdict = $this->reranker($this->program("printf 'SMP/S01-023 R\\nSMP/S02-001 R\\n'"))->rerank(TestImages::jpeg(200, 280), $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertStringContainsString('2 candidate numbers found', $verdict->detail);
    }

    public function testAMissingProgramIsUndecidedWithTheReasonAndIsLogged(): void
    {
        $logger = new RecordingLogger();
        $reranker = new OcrCardNumberReranker(new PhotoViews(), new TesseractReader($this->directory . '/no-such-program'), new CardNumberFinder(), $logger, 3.0);

        $verdict = $reranker->rerank(TestImages::jpeg(200, 280), $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertSame('ocr', $verdict->source);
        self::assertStringContainsString('is tesseract-ocr installed?', $verdict->detail);
        self::assertCount(1, $logger->messages());
    }

    public function testAProgramThatTakesTooLongIsUndecidedWithinTheTimeout(): void
    {
        $started = microtime(true);
        $reranker = $this->reranker($this->program('sleep 5'), 0.5);

        $verdict = $reranker->rerank(TestImages::jpeg(200, 280), $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertStringContainsString('did not finish within', $verdict->detail);
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    public function testTheTimeoutIsForAllViewsTogether(): void
    {
        $started = microtime(true);
        // Each run takes 0.3 s; the four views need 1.2 s, but only 0.7 s are allowed
        $verdict = $this->reranker($this->program('sleep 0.3; echo nothing'), 0.7)->rerank(TestImages::jpeg(200, 280), $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertStringContainsString('did not finish within', $verdict->detail);
        self::assertLessThan(1.1, microtime(true) - $started);
    }

    public function testATimeThatIsUsedUpBeforeTheFirstViewIsReadNeverStartsTheProgram(): void
    {
        $log = $this->directory . '/calls';

        $verdict = $this->reranker($this->program("echo x >> {$log}; echo 'SMP/S01-023 R'"), 0.000001)->rerank(TestImages::jpeg(200, 280), $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertStringContainsString('did not finish within', $verdict->detail);
        self::assertFileDoesNotExist($log);
    }

    public function testAProgramThatFailsIsUndecidedWithItsMessage(): void
    {
        $verdict = $this->reranker($this->program("echo 'Error during processing.' >&2; exit 1"))->rerank(TestImages::jpeg(200, 280), $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertSame('Tesseract exited with code 1: Error during processing.', $verdict->detail);
    }

    public function testSomethingThatIsNotAnImageIsUndecidedAndNeverStartsTheProgram(): void
    {
        $log = $this->directory . '/calls';

        $verdict = $this->reranker($this->program("echo x >> {$log}; echo 'SMP/S01-023 R'"))->rerank('this is not a photo', $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertSame('The photo is not an image', $verdict->detail);
        self::assertFileDoesNotExist($log);
    }

    public function testWithoutCandidatesThereIsNothingToPick(): void
    {
        $verdict = $this->reranker($this->program("echo 'SMP/S01-023 R'"))->rerank(TestImages::jpeg(200, 280), []);

        self::assertNull($verdict->pickedFindId);
    }

    public function testTheProgramGetsTheViewOnStdinAndTheSegmentationMode(): void
    {
        $args = $this->directory . '/args';
        $stdin = $this->directory . '/stdin';

        $this->reranker($this->program("echo \"\$@\" > {$args}; head -c 8 > {$stdin}; cat > /dev/null; echo 'SMP/S01-023 R'", false))->rerank(TestImages::jpeg(200, 280), $this->candidates());

        self::assertSame("stdin stdout --psm 11 -l eng\n", file_get_contents($args));
        self::assertSame("\x89PNG\r\n\x1a\n", file_get_contents($stdin), 'a PNG of the view');
    }

    /**
     * @return list<RerankCandidate>
     */
    private function candidates(): array
    {
        return [new RerankCandidate('SMP/S01-024 R', 'Sample Card B', null, 0.9), new RerankCandidate('SMP/S01-023 R', 'Sample Card A', null, 0.89), new RerankCandidate('SMP/S02-001 R', 'Sample Card C', null, 0.88)];
    }

    private function program(string $body, bool $readsInput = true): string
    {
        $path = $this->directory . '/tesseract-' . bin2hex(random_bytes(3));
        file_put_contents($path, "#!/bin/sh\n" . ($readsInput ? "cat > /dev/null\n" : '') . $body . "\n");
        chmod($path, 0o755);

        return $path;
    }

    private function reranker(string $program, float $timeout = 3.0): OcrCardNumberReranker
    {
        return new OcrCardNumberReranker(new PhotoViews(), new TesseractReader($program), new CardNumberFinder(), new RecordingLogger(), $timeout);
    }

    private function runs(string $log): int
    {
        $lines = file($log, \FILE_IGNORE_NEW_LINES);

        return $lines === false ? 0 : \count($lines);
    }
}
