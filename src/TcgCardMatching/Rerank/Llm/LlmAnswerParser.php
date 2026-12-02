<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

use App\TcgCardMatching\Rerank\Llm\Exception\UnusableLlmAnswerException;
use App\TcgCardMatching\Rerank\RerankCandidate;

/**
 * Reads the JSON object {"findId": ..., "reason": ...} out of the text of a model, with or without a code fence
 * around it. Only a findId of the candidates is accepted.
 */
final readonly class LlmAnswerParser
{
    private const int MAX_REASON_LENGTH = 160;

    /**
     * @param list<RerankCandidate> $candidates
     *
     * @throws UnusableLlmAnswerException
     */
    public function parse(string $text, array $candidates): LlmAnswer
    {
        $data = $this->decode($text);
        if (! \array_key_exists('findId', $data)) {
            throw new UnusableLlmAnswerException('The answer has no findId');
        }

        $reason = $data['reason'] ?? '';
        $reason = mb_substr(\is_string($reason) ? trim($reason) : '', 0, self::MAX_REASON_LENGTH);
        $findId = $data['findId'];
        if ($findId === null) {
            return new LlmAnswer(null, $reason);
        }

        $findId = \is_string($findId) || \is_int($findId) ? (string) $findId : '';
        foreach ($candidates as $candidate) {
            if ($candidate->findId === $findId) {
                return new LlmAnswer($findId, $reason);
            }
        }

        throw new UnusableLlmAnswerException('The answer names a findId that is none of the candidates');
    }

    /**
     * @return array<mixed>
     */
    private function decode(string $text): array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end < $start) {
            throw new UnusableLlmAnswerException('The answer contains no JSON object');
        }

        try {
            $data = json_decode(substr($text, $start, $end - $start + 1), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new UnusableLlmAnswerException('The answer is not valid JSON', 0, $e);
        }

        if (! \is_array($data)) {
            throw new UnusableLlmAnswerException('The answer is not a JSON object');
        }

        return $data;
    }
}
