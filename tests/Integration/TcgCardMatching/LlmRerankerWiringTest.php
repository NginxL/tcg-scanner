<?php

declare(strict_types=1);

namespace App\Tests\Integration\TcgCardMatching;

use App\TcgCardMatching\Rerank\CandidateRerankerInterface;
use App\TcgCardMatching\Rerank\Llm\LlmReranker;
use App\TcgCardMatching\Rerank\RerankCandidate;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * MATCH_RERANKER=llm resolves to the service id "app.reranker.llm"; it must be the LLM reranker with its platforms.
 */
#[CoversClass(LlmReranker::class)]
final class LlmRerankerWiringTest extends KernelTestCase
{
    public function testTheServiceExistsAndIsACandidateReranker(): void
    {
        self::bootKernel();

        $reranker = self::getContainer()->get('app.reranker.llm');

        self::assertInstanceOf(CandidateRerankerInterface::class, $reranker);
        self::assertInstanceOf(LlmReranker::class, $reranker);
    }

    public function testWithoutKeysItAnswersUndecidedWithoutAnyRequest(): void
    {
        self::bootKernel();
        $reranker = self::getContainer()->get('app.reranker.llm');
        self::assertInstanceOf(CandidateRerankerInterface::class, $reranker);

        $verdict = $reranker->rerank('jpeg', [new RerankCandidate('card-a', 'Sample Card A', null, 0.9)]);

        self::assertNull($verdict->pickedFindId);
    }
}
