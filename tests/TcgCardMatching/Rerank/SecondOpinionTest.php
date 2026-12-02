<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank;

use App\TcgCardMatching\Rerank\RerankCandidate;
use App\TcgCardMatching\Rerank\RerankSettings;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\TcgCardMatching\Rerank\SecondOpinion;
use App\Tests\Stub\ScriptedReranker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SecondOpinion::class)]
#[UsesClass(RerankSettings::class)]
#[UsesClass(RerankVerdict::class)]
#[UsesClass(RerankCandidate::class)]
final class SecondOpinionTest extends TestCase
{
    public function testIsAskedWhenTheVectorSearchAloneIsNotClear(): void
    {
        $reranker = new ScriptedReranker(['A']);

        $verdict = new SecondOpinion($reranker, new RerankSettings('ocr'))->ask('jpeg', $this->candidates(), false);

        self::assertSame('A', $verdict?->pickedFindId);
        self::assertCount(1, $reranker->asked());
    }

    public function testIsNotAskedWhenTheVectorSearchAloneIsClear(): void
    {
        $reranker = new ScriptedReranker(['A']);

        self::assertNull(new SecondOpinion($reranker, new RerankSettings('ocr'))->ask('jpeg', $this->candidates(), true));
        self::assertSame([], $reranker->asked());
    }

    public function testIsNotAskedWhenNoSecondOpinionIsConfigured(): void
    {
        $reranker = new ScriptedReranker(['A']);

        self::assertNull(new SecondOpinion($reranker, new RerankSettings('none'))->ask('jpeg', $this->candidates(), false));
        self::assertSame([], $reranker->asked());
    }

    public function testIsNotAskedWithoutCandidates(): void
    {
        $reranker = new ScriptedReranker(['A']);

        self::assertNull(new SecondOpinion($reranker, new RerankSettings('ocr'))->ask('jpeg', [], false));
        self::assertSame([], $reranker->asked());
    }

    public function testAPickIsSavedAccordingToTheSetting(): void
    {
        self::assertTrue(new SecondOpinion(new ScriptedReranker(), new RerankSettings('ocr', true))->savesPick());
        self::assertFalse(new SecondOpinion(new ScriptedReranker(), new RerankSettings('ocr', false))->savesPick());
    }

    /**
     * @return list<RerankCandidate>
     */
    private function candidates(): array
    {
        return [new RerankCandidate('A', 'Sample Card A', null, 0.9)];
    }
}
