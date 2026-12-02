<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank;

use App\TcgCardMatching\Exception\InvalidMatchSettingsException;
use App\TcgCardMatching\Rerank\ChainReranker;
use App\TcgCardMatching\Rerank\ChainRerankerFactory;
use App\TcgCardMatching\Rerank\RerankCandidate;
use App\TcgCardMatching\Rerank\RerankSettings;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\Tests\Stub\ScriptedReranker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;

#[CoversClass(ChainRerankerFactory::class)]
#[UsesClass(ChainReranker::class)]
#[UsesClass(RerankSettings::class)]
#[UsesClass(RerankVerdict::class)]
#[UsesClass(RerankCandidate::class)]
#[UsesClass(InvalidMatchSettingsException::class)]
final class ChainRerankerFactoryTest extends TestCase
{
    public function testNoneGivesAnEmptyChain(): void
    {
        self::assertCount(0, $this->factory('none')->create());
    }

    public function testBuildsTheChainInTheOrderOfTheSetting(): void
    {
        $ocr = new ScriptedReranker([null], 'ocr');
        $llm = new ScriptedReranker(['A'], 'llm');
        $chain = $this->factory('llm,ocr', [
            'ocr' => $ocr,
            'llm' => $llm,
        ])->create();

        $verdict = $chain->rerank('jpeg', [new RerankCandidate('A', 'Sample Card A', null, 0.9)]);

        self::assertCount(2, $chain);
        self::assertSame('llm', $verdict->source);
        self::assertSame([], $ocr->asked(), 'the llm comes first and was sure');
    }

    public function testANameWithoutAnImplementationStopsTheBuildWithAClearMessage(): void
    {
        $this->expectException(InvalidMatchSettingsException::class);
        $this->expectExceptionMessage('MATCH_RERANKER names "llm", but this installation has no second opinion by that name');

        $this->factory('ocr,llm', [
            'ocr' => new ScriptedReranker(),
        ])->create();
    }

    public function testTheEvaluationBuildsItsOwnListWhateverTheSettingSays(): void
    {
        $factory = $this->factory('none', [
            'ocr' => new ScriptedReranker(),
        ]);

        self::assertCount(1, $factory->forNames(['ocr']));
    }

    /**
     * @param array<string, ScriptedReranker> $available
     */
    private function factory(string $setting, array $available = []): ChainRerankerFactory
    {
        $services = array_map(static fn (ScriptedReranker $r): \Closure => static fn (): ScriptedReranker => $r, $available);

        return new ChainRerankerFactory(new RerankSettings($setting), new ServiceLocator($services), new NullLogger());
    }
}
