<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm\Exception;

/**
 * The model answered, but not with the JSON we asked for or with a findId that is none of the candidates.
 */
final class UnusableLlmAnswerException extends \RuntimeException
{
}
