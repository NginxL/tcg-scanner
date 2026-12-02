<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank;

use App\TcgCardMatching\Rerank\ChainReranker;
use App\TcgCardMatching\Rerank\RerankCandidate;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\Tests\Stub\ScriptedReranker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(ChainReranker::class)]
#[UsesClass(RerankVerdict::class)]
#[UsesClass(RerankCandidate::class)]
final class ChainRerankerTest extends TestCase
{
    public function testAsksInOrderAndStopsAtTheFirstThatIsSure(): void
    {
        $first = new ScriptedReranker([null], 'first');
        $second = new ScriptedReranker(['B'], 'second');
        $third = new ScriptedReranker(['A'], 'third');

        $verdict = new ChainReranker([$first, $second, $third], new NullLogger())->rerank('jpeg', $this->candidates());

        self::assertSame('B', $verdict->pickedFindId);
        self::assertSame('second', $verdict->source);
        self::assertCount(1, $first->asked());
        self::assertCount(1, $second->asked());
        self::assertSame([], $third->asked(), 'nobody is asked after one is sure');
    }

    public function testTheFirstSecondOpinionThatIsSureIsNotCorrectedByTheNext(): void
    {
        $verdict = new ChainReranker([new ScriptedReranker(['A'], 'first'), new ScriptedReranker(['B'], 'second')], new NullLogger())->rerank('jpeg', $this->candidates());

        self::assertSame('A', $verdict->pickedFindId);
    }

    public function testWhenNobodyIsSureTheAnswerIsUndecidedAndNamesEveryone(): void
    {
        $chain = new ChainReranker([
            new ScriptedReranker([new RerankVerdict(null, 'ocr', 'no number found')]),
            new ScriptedReranker([new RerankVerdict(null, 'llm:model', 'not sure')]),
        ], new NullLogger());

        $verdict = $chain->rerank('jpeg', $this->candidates());

        self::assertNull($verdict->pickedFindId);
        self::assertSame('ocr,llm:model', $verdict->source);
        self::assertSame('ocr: no number found; llm:model: not sure', $verdict->detail);
    }

    public function testASecondOpinionThatThrowsCountsAsUndecidedAndTheNextOneIsAsked(): void
    {
        $chain = new ChainReranker([new ScriptedReranker([new \RuntimeException('boom')]), new ScriptedReranker(['B'], 'second')], new NullLogger());

        $verdict = $chain->rerank('jpeg', $this->candidates());

        self::assertSame('B', $verdict->pickedFindId);
    }

    public function testANameThatIsNotACandidateIsNeverPassedOn(): void
    {
        $chain = new ChainReranker([new ScriptedReranker(['Z'], 'wrong'), new ScriptedReranker(['A'], 'right')], new NullLogger());

        $verdict = $chain->rerank('jpeg', $this->candidates());

        self::assertSame('A', $verdict->pickedFindId);
        self::assertNull(new ChainReranker([new ScriptedReranker(['Z'], 'wrong')], new NullLogger())->rerank('jpeg', $this->candidates())->pickedFindId);
    }

    public function testAnEmptyChainIsUndecided(): void
    {
        $chain = new ChainReranker([], new NullLogger());

        self::assertCount(0, $chain);
        self::assertNull($chain->rerank('jpeg', $this->candidates())->pickedFindId);
    }

    public function testCountsTheSecondOpinions(): void
    {
        self::assertCount(2, new ChainReranker([new ScriptedReranker(), new ScriptedReranker()], new NullLogger()));
    }

    /**
     * @return list<RerankCandidate>
     */
    private function candidates(): array
    {
        return [new RerankCandidate('A', 'Sample Card A', null, 0.9), new RerankCandidate('B', 'Sample Card B', null, 0.89)];
    }
}
