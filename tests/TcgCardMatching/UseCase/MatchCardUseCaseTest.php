<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\UseCase;

use App\Shared\TcgCard\Document\TcgCard as TcgCardDocument;
use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\FindId;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Exception\InvalidMatchSettingsException;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Query\MatchQuery;
use App\TcgCardMatching\UseCase\MatchCardUseCase;
use App\TcgCardMatching\UseCase\MatchResult;
use App\TcgCardMatching\UseCase\MatchResultCandidate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Image;

#[CoversClass(MatchCardUseCase::class)]
#[CoversClass(MatchResult::class)]
#[UsesClass(MatchPolicy::class)]
#[UsesClass(MatchResultCandidate::class)]
#[UsesClass(MatchQuery::class)]
#[UsesClass(InvalidMatchSettingsException::class)]
final class MatchCardUseCaseTest extends TestCase
{
    private const string PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==';

    /**
     * @return iterable<string, array{list<float>, bool}>
     */
    public static function autoSaveByScores(): iterable
    {
        yield 'one clear match' => [[0.97], true];
        yield 'one weak match' => [[0.88], false];
        yield 'a clear winner with a weak runner-up' => [[0.97, 0.86], true];
        yield 'a close runner-up' => [[0.97, 0.96], false];
        yield 'two weak matches' => [[0.88, 0.86], false];
        yield 'five candidates, the first leads clearly' => [[0.99, 0.90, 0.89, 0.88, 0.87], true];
    }

    /**
     * @param list<float> $scores
     */
    #[DataProvider('autoSaveByScores')]
    public function testTheAnswerSaysWhetherTheBestMatchIsClearEnough(array $scores, bool $expected): void
    {
        $result = $this->match($scores);

        self::assertCount(\count($scores), $result->candidates);
        self::assertSame($expected, $result->autoSave);
    }

    public function testNothingAboveTheMinimumScoreIsNoMatchAndNeverSavedOnItsOwn(): void
    {
        $result = $this->match([0.85, 0.80, 0.10]);

        self::assertSame([], $result->candidates);
        self::assertFalse($result->autoSave);
    }

    public function testNoCandidatesAtAllDoNotAskTheDatabase(): void
    {
        $repository = $this->createMock(TcgCardRepositoryInterface::class);
        $repository->expects(self::never())->method('findBy');

        $result = new MatchCardUseCase($this->matcher([]), $repository, new MatchPolicy())(Image::fromDataUrl(self::PNG));

        self::assertSame([], $result->candidates);
        self::assertFalse($result->autoSave);
    }

    public function testOnlyTheConfiguredNumberOfCandidatesIsReturnedBestFirst(): void
    {
        $result = $this->match([0.99, 0.97, 0.95, 0.93, 0.91, 0.89, 0.87], new MatchPolicy(maxCandidates: 5));

        self::assertSame([0.99, 0.97, 0.95, 0.93, 0.91], array_map(static fn (MatchResultCandidate $c): float => $c->score, $result->candidates));
    }

    public function testASingleCandidateCanBeAskedFor(): void
    {
        $result = $this->match([0.99, 0.97, 0.95], new MatchPolicy(maxCandidates: 1));

        self::assertCount(1, $result->candidates);
        self::assertSame(0.99, $result->candidates[0]->score);
        // The cut is made before the decision, but the runner-up that was cut does not count as a rival
        self::assertTrue($result->autoSave);
    }

    public function testTheMinimumScoreComesFromTheConfiguration(): void
    {
        $result = $this->match([0.80, 0.75, 0.60], new MatchPolicy(minScore: 0.70));

        self::assertCount(2, $result->candidates);
    }

    public function testCandidatesAreSortedEvenWhenTheMatcherReturnsThemInAnotherOrder(): void
    {
        $result = $this->match([0.91, 0.99, 0.95]);

        self::assertSame([0.99, 0.95, 0.91], array_map(static fn (MatchResultCandidate $c): float => $c->score, $result->candidates));
    }

    public function testACandidateWithoutARowInTheDatabaseIsLeftOutAndDoesNotCountAsRunnerUp(): void
    {
        $matcher = $this->matcher([0.97, 0.96, 0.90]);
        $repository = self::createStub(TcgCardRepositoryInterface::class);
        // The runner-up (index 1, 0.96) is unknown: the best card then leads the next one by 0.07
        $repository->method('findBy')->willReturn([$this->card(0), $this->card(2)]);

        $result = new MatchCardUseCase($matcher, $repository, new MatchPolicy())(Image::fromDataUrl(self::PNG));

        self::assertSame([0.97, 0.90], array_map(static fn (MatchResultCandidate $c): float => $c->score, $result->candidates));
        self::assertTrue($result->autoSave);
    }

    public function testTheResultKeepsTheShapeOfTheApi(): void
    {
        $result = $this->match([0.97, 0.90]);

        self::assertSame([
            [
                'score' => 0.97,
                'tcgCard' => [
                    'name' => 'Sample Card 0',
                    'findId' => 'SAMPLE-0 R',
                ],
            ],
            [
                'score' => 0.90,
                'tcgCard' => [
                    'name' => 'Sample Card 1',
                    'findId' => 'SAMPLE-1 R',
                ],
            ],
        ], $result->toArray());
    }

    /**
     * @param list<float> $scores best first unless the test wants otherwise
     */
    private function match(array $scores, ?MatchPolicy $policy = null): MatchResult
    {
        $repository = self::createStub(TcgCardRepositoryInterface::class);
        $repository->method('findBy')->willReturn(array_map($this->card(...), array_keys($scores)));

        return new MatchCardUseCase($this->matcher($scores), $repository, $policy ?? new MatchPolicy())(Image::fromDataUrl(self::PNG));
    }

    /**
     * @param list<float> $scores
     */
    private function matcher(array $scores): CardMatcherInterface
    {
        $candidates = [];
        foreach ($scores as $index => $score) {
            $candidate = new MatchCandidate();
            $candidate->score = $score;
            $candidate->tcgCard = new TcgCardDocument($this->findId($index), 'Sample Card ' . $index, []);
            $candidates[] = $candidate;
        }

        return new readonly class($candidates) implements CardMatcherInterface {
            /**
             * @param list<MatchCandidate> $candidates
             */
            public function __construct(
                private array $candidates,
            ) {
            }

            public function match(MatchQuery $query): array
            {
                return $this->candidates;
            }
        };
    }

    private function findId(int $index): string
    {
        return FindId::fromCardNumberAndRarity(new CardNumber('SAMPLE-' . $index), new Rarity('R'))->value();
    }

    private function card(int $index): TcgCard
    {
        return new TcgCard()
            ->setName('Sample Card ' . $index)
            ->setCardNumber(new CardNumber('SAMPLE-' . $index))
            ->setRarity(new Rarity('R'));
    }
}
