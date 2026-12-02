<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank;

use App\TcgCardMatching\Exception\InvalidMatchSettingsException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Which second opinions the matching asks, and what a pick does. The values come from the environment (MATCH_RERANKER,
 * MATCH_RERANK_AUTO_SAVE, MATCH_OCR_TIMEOUT, documented in .env). A wrong value fails the construction with a message
 * that names the variable.
 */
final readonly class RerankSettings
{
    public const string NONE = 'none';

    public const string OCR = 'ocr';

    public const string LLM = 'llm';

    public const float MAX_OCR_TIMEOUT = 30.0;

    /**
     * @var list<string> the second opinions in the order they are asked; empty for "none"
     */
    public array $rerankers;

    public function __construct(
        #[Autowire('%env(MATCH_RERANKER)%')]
        string $reranker = self::NONE,
        #[Autowire('%env(bool:MATCH_RERANK_AUTO_SAVE)%')]
        public bool $autoSave = true,
        #[Autowire('%env(float:MATCH_OCR_TIMEOUT)%')]
        public float $ocrTimeout = 3.0,
    ) {
        $this->rerankers = self::parse($reranker);
        if (is_nan($ocrTimeout) || $ocrTimeout <= 0.0 || $ocrTimeout > self::MAX_OCR_TIMEOUT) {
            throw InvalidMatchSettingsException::outOfRange('MATCH_OCR_TIMEOUT', $ocrTimeout, \sprintf('a number of seconds above 0 and up to %d', (int) self::MAX_OCR_TIMEOUT));
        }
    }

    public function enabled(): bool
    {
        return $this->rerankers !== [];
    }

    /**
     * @return list<string> the names of a comma list such as "ocr,llm"; "none" or nothing gives an empty list
     */
    public static function parse(string $value, string $variable = 'MATCH_RERANKER'): array
    {
        $names = array_values(array_filter(array_map(static fn (string $name): string => strtolower(trim($name)), explode(',', $value)), static fn (string $name): bool => $name !== ''));
        if ($names === [] || $names === [self::NONE]) {
            return [];
        }
        $expected = \sprintf('"%s", "%s", "%s" or a comma list of "%s" and "%s" without repeats', self::NONE, self::OCR, self::LLM, self::OCR, self::LLM);
        if (array_unique($names) !== $names || array_any($names, static fn (string $name): bool => ! \in_array($name, [self::OCR, self::LLM], true))) {
            throw InvalidMatchSettingsException::notAllowed($variable, $value, $expected);
        }

        return $names;
    }
}
