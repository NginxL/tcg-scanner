<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank\Llm;

use App\TcgCardMatching\Rerank\Llm\Exception\UnusableLlmAnswerException;
use App\TcgCardMatching\Rerank\Llm\LlmAnswer;
use App\TcgCardMatching\Rerank\Llm\LlmAnswerParser;
use App\TcgCardMatching\Rerank\RerankCandidate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(LlmAnswerParser::class)]
final class LlmAnswerParserTest extends TestCase
{
    public function testAFindIdOfTheCandidatesIsAccepted(): void
    {
        $answer = $this->parse('{"findId": "card-b", "reason": "same artwork"}');

        self::assertSame('card-b', $answer->findId);
        self::assertSame('same artwork', $answer->reason);
    }

    public function testNullMeansTheModelIsNotSure(): void
    {
        $answer = $this->parse('{"findId": null, "reason": "two candidates look alike"}');

        self::assertNull($answer->findId);
        self::assertSame('two candidates look alike', $answer->reason);
    }

    public function testJsonInACodeFenceWithChatterAroundItIsRead(): void
    {
        $answer = $this->parse("Sure, here you go:\n```json\n{\"findId\": \"card-a\", \"reason\": \"x\"}\n```\nAnything else?");

        self::assertSame('card-a', $answer->findId);
    }

    public function testANumericFindIdIsComparedAsText(): void
    {
        $candidates = [new RerankCandidate('42', 'Sample Card A', null, 0.9)];

        self::assertSame('42', new LlmAnswerParser()->parse('{"findId": 42}', $candidates)->findId);
    }

    public function testALongReasonIsShortened(): void
    {
        $answer = $this->parse('{"findId": null, "reason": "' . str_repeat('a', 500) . '"}');

        self::assertSame(160, mb_strlen($answer->reason));
    }

    #[DataProvider('unusableAnswers')]
    public function testAnythingElseIsUnusable(string $text): void
    {
        $this->expectException(UnusableLlmAnswerException::class);

        $this->parse($text);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableAnswers(): iterable
    {
        yield 'a findId that is none of the candidates' => ['{"findId": "card-z", "reason": "x"}'];
        yield 'a case-changed findId' => ['{"findId": "CARD-A"}'];
        yield 'a list as findId' => ['{"findId": ["card-a"]}'];
        yield 'no findId' => ['{"reason": "x"}'];
        yield 'plain prose' => ['The first one, I think.'];
        yield 'broken json' => ['{"findId": "card-a",'];
        yield 'an empty answer' => [''];
        yield 'a json list' => ['[1, 2]'];
    }

    private function parse(string $text): LlmAnswer
    {
        return new LlmAnswerParser()->parse($text, [
            new RerankCandidate('card-a', 'Sample Card A', null, 0.95),
            new RerankCandidate('card-b', 'Sample Card B', null, 0.93),
        ]);
    }
}
