<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Evaluation;

use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\TcgCardMatching\Evaluation\CountingRecognitionBudget;
use App\TcgCardMatching\Evaluation\EvaluationOptions;
use App\TcgCardMatching\Evaluation\Gd;
use App\TcgCardMatching\Evaluation\Manifest\ManifestEntry;
use App\TcgCardMatching\Evaluation\PhotoPreparer;
use App\TcgCardMatching\Evaluation\RecognitionEvaluator;
use App\TcgCardMatching\Evaluation\Statistics\PhotoOutcome;
use App\TcgCardMatching\Evaluation\Statistics\ScoredCard;
use App\TcgCardMatching\Exception\VectorizationFailedException;
use App\TcgCardMatching\Exception\VectorSearchFailedException;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Query\MatchQuery;
use App\Tests\Stub\ScriptedCardMatcher;
use App\Tests\Support\At;
use App\Tests\Support\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(RecognitionEvaluator::class)]
#[CoversClass(CountingRecognitionBudget::class)]
#[UsesClass(PhotoPreparer::class)]
#[UsesClass(PhotoOutcome::class)]
#[UsesClass(ScoredCard::class)]
#[UsesClass(ManifestEntry::class)]
#[UsesClass(MatchQuery::class)]
#[UsesClass(Gd::class)]
#[UsesClass(\App\TcgCardMatching\Evaluation\ExifOrientation::class)]
final class RecognitionEvaluatorTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/evaluator-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        foreach (['p1', 'p2', 'p3', 'p4', 'p5'] as $name) {
            file_put_contents($this->directory . '/' . $name . '.jpg', TestImages::jpeg(320, 450));
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAsksOnceAndWithThePreparedPhotoPerPhotoAndKeepsTheRawCandidatesBestFirst(): void
    {
        $budget = new CountingRecognitionBudget();
        $matcher = new ScriptedCardMatcher([
            [
                'A' => 0.7,
                'B' => 0.8,
            ],
            [
                'A' => 0.93,
                'C' => 0.2,
            ],
        ], $budget);

        $outcomes = $this->evaluator($matcher)->evaluate($this->directory, $this->entries('p1', 'p2'));

        self::assertSame(2, $budget->calls());
        self::assertCount(2, $matcher->queries());
        $image = At::of(At::of($matcher->queries(), 0)->images, 0);
        $info = getimagesizefromstring($image->asBinary());
        self::assertIsArray($info);
        self::assertSame([800, 1125, 'image/jpeg'], [$info[0], $info[1], $info['mime']], 'the photo is sent as the scan page sends it');
        self::assertSame(['B', 'A'], array_map(static fn (ScoredCard $c): string => $c->findId, At::of($outcomes, 0)->candidates), 'best score first, whatever the order of the answer');
        self::assertSame(2, At::of($outcomes, 0)->rankOfExpected());
        self::assertSame(1, At::of($outcomes, 1)->rankOfExpected());
        self::assertSame('p1.jpg', At::of($outcomes, 0)->file);
    }

    public function testKeepsCandidatesBelowTheWebThreshold(): void
    {
        $matcher = new ScriptedCardMatcher([[
            'A' => 0.30,
            'B' => 0.10,
        ]]);

        $outcomes = $this->evaluator($matcher)->evaluate($this->directory, $this->entries('p1'));

        self::assertCount(2, At::of($outcomes, 0)->candidates, 'the 0.85 cut of MatchCardUseCase is not applied');
    }

    public function testAFailedPhotoIsRecordedAndTheRunGoesOn(): void
    {
        $matcher = new ScriptedCardMatcher([
            VectorizationFailedException::fromPrevious('Failed to vectorize the match query', new \RuntimeException('boom')),
            [
                'A' => 0.9,
            ],
        ]);
        $seen = [];

        $outcomes = $this->evaluator($matcher)->evaluate(
            $this->directory,
            $this->entries('p1', 'p2'),
            new EvaluationOptions(onOutcome: static function (PhotoOutcome $outcome) use (&$seen): void {
                $seen[] = $outcome->file;
            }),
        );

        self::assertCount(2, $outcomes);
        self::assertTrue(At::of($outcomes, 0)->failed());
        self::assertSame('Failed to vectorize the match query', At::of($outcomes, 0)->error);
        self::assertFalse(At::of($outcomes, 1)->failed());
        self::assertSame(['p1.jpg', 'p2.jpg'], $seen);
    }

    public function testAnUnreadablePhotoIsRecordedWithoutACall(): void
    {
        file_put_contents($this->directory . '/broken.jpg', 'not an image');
        $budget = new CountingRecognitionBudget();
        $matcher = new ScriptedCardMatcher([[
            'A' => 0.9,
        ]], $budget);

        $outcomes = $this->evaluator($matcher)->evaluate($this->directory, $this->entries('broken', 'p1'));

        self::assertTrue(At::of($outcomes, 0)->failed());
        self::assertSame(1, $budget->calls(), 'only the readable photo cost a call');
        self::assertSame(1, At::of($outcomes, 1)->rankOfExpected());
    }

    public function testStopsAfterThreeFailuresInARowSoThatADeadServiceDoesNotBurnTheSet(): void
    {
        $failure = VectorSearchFailedException::fromPrevious('The vector search failed', new \RuntimeException('down'));
        $matcher = new ScriptedCardMatcher([
            $failure, $failure, $failure, [
                'A' => 0.9,
            ], [
                'A' => 0.9,
            ]]);

        $outcomes = $this->evaluator($matcher)->evaluate($this->directory, $this->entries('p1', 'p2', 'p3', 'p4', 'p5'));

        self::assertCount(RecognitionEvaluator::MAX_CONSECUTIVE_FAILURES, $outcomes);
        self::assertCount(3, $matcher->queries(), 'no call after the third failure');
    }

    public function testASuccessResetsTheCountOfFailuresInARow(): void
    {
        $failure = VectorSearchFailedException::fromPrevious('The vector search failed', new \RuntimeException('down'));
        $matcher = new ScriptedCardMatcher([$failure, $failure, [
            'A' => 0.9,
        ], $failure, $failure]);

        $outcomes = $this->evaluator($matcher)->evaluate($this->directory, $this->entries('p1', 'p2', 'p3', 'p4', 'p5'));

        self::assertCount(5, $outcomes);
    }

    public function testTheCountingBudgetNeverRefuses(): void
    {
        $budget = new CountingRecognitionBudget();
        for ($i = 0; $i < 5000; ++$i) {
            $budget->consume();
        }

        self::assertSame(5000, $budget->calls());
    }

    /**
     * @return list<ManifestEntry>
     */
    private function entries(string ...$names): array
    {
        return array_values(array_map(static fn (string $name): ManifestEntry => new ManifestEntry($name . '.jpg', 'A', 2), $names));
    }

    private function evaluator(ScriptedCardMatcher $matcher): RecognitionEvaluator
    {
        return new RecognitionEvaluator($matcher, new PhotoPreparer(), new MatchPolicy(), self::createStub(TcgCardRepositoryInterface::class));
    }
}
