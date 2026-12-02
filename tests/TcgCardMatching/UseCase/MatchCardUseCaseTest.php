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
use App\TcgCardMatching\Rerank\RerankSettings;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\TcgCardMatching\Rerank\SecondOpinion;
use App\TcgCardMatching\UseCase\MatchCardUseCase;
use App\TcgCardMatching\UseCase\MatchResult;
use App\TcgCardMatching\UseCase\MatchResultCandidate;
use App\Tests\Stub\ScriptedReranker;
use App\Tests\Support\At;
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
#[UsesClass(SecondOpinion::class)]
#[UsesClass(RerankSettings::class)]
#[UsesClass(RerankVerdict::class)]
#[UsesClass(\App\TcgCardMatching\Rerank\RerankCandidate::class)]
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

    public function testAnUnclearMatchAsksTheSecondOpinionWithTheShownCandidatesAndThePhoto(): void
    {
        $reranker = new ScriptedReranker([null]);

        $result = $this->matchWithOpinion([0.97, 0.96, 0.90], $reranker);

        $asked = $reranker->asked();
        self::assertCount(1, $asked);
        self::assertSame(['SAMPLE-0 R', 'SAMPLE-1 R', 'SAMPLE-2 R'], array_map(static fn (\App\TcgCardMatching\Rerank\RerankCandidate $c): string => $c->findId, At::of($asked, 0)));
        self::assertSame(['Sample Card 0', 'Sample Card 1', 'Sample Card 2'], array_map(static fn (\App\TcgCardMatching\Rerank\RerankCandidate $c): string => $c->name, At::of($asked, 0)));
        self::assertSame([0.97, 0.96, 0.90], array_map(static fn (\App\TcgCardMatching\Rerank\RerankCandidate $c): float => $c->score, At::of($asked, 0)));
        self::assertSame('stub', $result->secondOpinion?->source);
    }

    public function testAClearMatchDoesNotAskTheSecondOpinion(): void
    {
        $reranker = new ScriptedReranker(['SAMPLE-1 R']);

        $result = $this->matchWithOpinion([0.97, 0.90], $reranker);

        self::assertSame([], $reranker->asked());
        self::assertNull($result->secondOpinion);
        self::assertTrue($result->autoSave);
        self::assertSame([0.97, 0.90], array_map(static fn (MatchResultCandidate $c): float => $c->score, $result->candidates));
    }

    public function testNoMatchDoesNotAskTheSecondOpinion(): void
    {
        $reranker = new ScriptedReranker(['SAMPLE-0 R']);

        $result = $this->matchWithOpinion([0.80, 0.70], $reranker);

        self::assertSame([], $reranker->asked());
        self::assertNull($result->secondOpinion);
    }

    public function testNothingIsAskedWhenNoSecondOpinionIsConfigured(): void
    {
        $reranker = new ScriptedReranker(['SAMPLE-1 R']);

        $result = $this->matchWithOpinion([0.97, 0.96], $reranker, new RerankSettings('none'));

        self::assertSame([], $reranker->asked());
        self::assertNull($result->secondOpinion);
        self::assertFalse($result->autoSave);
    }

    public function testAPickMovesToTheFrontAndIsSavedOnItsOwn(): void
    {
        $result = $this->matchWithOpinion([0.97, 0.96, 0.90], new ScriptedReranker(['SAMPLE-2 R']));

        self::assertSame(['SAMPLE-2 R', 'SAMPLE-0 R', 'SAMPLE-1 R'], array_map(static fn (MatchResultCandidate $c): ?string => $c->card->getFindId()?->value(), $result->candidates));
        self::assertSame([0.90, 0.97, 0.96], array_map(static fn (MatchResultCandidate $c): float => $c->score, $result->candidates), 'every candidate keeps its own score');
        self::assertTrue($result->autoSave);
        self::assertSame('SAMPLE-2 R', $result->secondOpinion?->pickedFindId);
    }

    public function testAPickIsOnlyMovedToTheFrontWhenSavingItIsSwitchedOff(): void
    {
        $result = $this->matchWithOpinion([0.97, 0.96, 0.90], new ScriptedReranker(['SAMPLE-1 R']), new RerankSettings('ocr', false));

        self::assertSame(['SAMPLE-1 R', 'SAMPLE-0 R', 'SAMPLE-2 R'], array_map(static fn (MatchResultCandidate $c): ?string => $c->card->getFindId()?->value(), $result->candidates));
        self::assertFalse($result->autoSave);
        self::assertSame('SAMPLE-1 R', $result->secondOpinion?->pickedFindId);
    }

    public function testASecondOpinionThatIsNotSureChangesNothingButIsReported(): void
    {
        $result = $this->matchWithOpinion([0.97, 0.96, 0.90], new ScriptedReranker([new RerankVerdict(null, 'ocr', 'no number found')]));

        self::assertSame([0.97, 0.96, 0.90], array_map(static fn (MatchResultCandidate $c): float => $c->score, $result->candidates));
        self::assertFalse($result->autoSave);
        self::assertSame('ocr', $result->secondOpinion?->source);
        self::assertNull($result->secondOpinion->pickedFindId);
    }

    public function testAPickThatIsNotAmongTheCandidatesIsIgnored(): void
    {
        $result = $this->matchWithOpinion([0.97, 0.96], new ScriptedReranker(['OTHER 1']));

        self::assertSame([0.97, 0.96], array_map(static fn (MatchResultCandidate $c): float => $c->score, $result->candidates));
        self::assertFalse($result->autoSave);
        self::assertNull($result->secondOpinion?->pickedFindId);
    }

    public function testThePickCanBeTheCandidateThatWasAlreadyFirst(): void
    {
        $result = $this->matchWithOpinion([0.97, 0.96], new ScriptedReranker(['SAMPLE-0 R']));

        self::assertSame([0.97, 0.96], array_map(static fn (MatchResultCandidate $c): float => $c->score, $result->candidates));
        self::assertTrue($result->autoSave, 'a close runner-up no longer matters once the card number confirms the best candidate');
    }

    /**
     * @param list<float> $scores
     */
    private function matchWithOpinion(array $scores, ScriptedReranker $reranker, RerankSettings $settings = new RerankSettings('ocr')): MatchResult
    {
        $repository = self::createStub(TcgCardRepositoryInterface::class);
        $repository->method('findBy')->willReturn(array_map($this->card(...), array_keys($scores)));

        return new MatchCardUseCase($this->matcher($scores), $repository, new MatchPolicy(), new SecondOpinion($reranker, $settings))(Image::fromDataUrl(self::PNG));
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
