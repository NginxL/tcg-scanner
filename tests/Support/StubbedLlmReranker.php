<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\TcgCardMatching\Rerank\Llm\LlmAnswerParser;
use App\TcgCardMatching\Rerank\Llm\LlmAsker;
use App\TcgCardMatching\Rerank\Llm\LlmConfiguration;
use App\TcgCardMatching\Rerank\Llm\LlmCooldown;
use App\TcgCardMatching\Rerank\Llm\LlmDailyBudget;
use App\TcgCardMatching\Rerank\Llm\LlmPromptBuilder;
use App\TcgCardMatching\Rerank\Llm\LlmReranker;
use App\Tests\Stub\ScriptedLlmPlatform;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The real LlmReranker over a scripted platform: no request leaves the process.
 */
final class StubbedLlmReranker
{
    public const string MODEL = 'vendor/model-a:free';

    public static function over(ScriptedLlmPlatform $platform): LlmReranker
    {
        $logger = new NullLogger();

        return new LlmReranker(
            new LlmConfiguration('openrouter:' . self::MODEL, 'test-key', '', 8.0, $logger),
            new LlmCooldown(new ArrayAdapter(), 600, new \Symfony\Component\Clock\MockClock('2026-12-02 10:00:00')),
            new LlmAsker(
                new ServiceLocator([
                    'openrouter' => static fn (): ScriptedLlmPlatform => $platform,
                ]),
                new LlmPromptBuilder(),
                new LlmAnswerParser(),
                new \App\TcgCardMatching\Rerank\Llm\LlmImageUrlSupport(new ArrayAdapter()),
            ),
            new LlmDailyBudget(new RateLimiterFactory([
                'id' => 'llm_daily',
                'policy' => 'fixed_window',
                'limit' => 100,
                'interval' => '1 day',
            ], new InMemoryStorage()), 100),
            $logger,
        );
    }
}
