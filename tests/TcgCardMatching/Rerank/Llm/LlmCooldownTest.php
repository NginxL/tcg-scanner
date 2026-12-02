<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank\Llm;

use App\TcgCardMatching\Rerank\Llm\LlmCooldown;
use App\TcgCardMatching\Rerank\Llm\LlmModel;
use App\TcgCardMatching\Rerank\Llm\LlmPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

#[CoversClass(LlmCooldown::class)]
final class LlmCooldownTest extends TestCase
{
    public function testOnlyTheModelThatWasCooledDownIsSkipped(): void
    {
        $cooldown = new LlmCooldown(new ArrayAdapter(), 600, new MockClock('2026-12-02 10:00:00'));
        $limited = new LlmModel(LlmPlatform::OpenRouter, 'vendor/model-a:free');
        $other = new LlmModel(LlmPlatform::OpenRouter, 'vendor/model-b:free');

        self::assertFalse($cooldown->isCoolingDown($limited));
        $cooldown->coolDown($limited);

        self::assertTrue($cooldown->isCoolingDown($limited));
        self::assertFalse($cooldown->isCoolingDown($other));
    }

    public function testTheCooldownEnds(): void
    {
        $clock = new MockClock('2026-12-02 10:00:00');
        $cache = new ArrayAdapter(0, false, 0, 0, $clock);
        $cooldown = new LlmCooldown($cache, 600, $clock);
        $model = new LlmModel(LlmPlatform::Gemini, 'flash-x');
        $cooldown->coolDown($model);

        $clock->sleep(599);
        self::assertTrue($cooldown->isCoolingDown($model));
        $clock->sleep(2);
        self::assertFalse($cooldown->isCoolingDown($model));
    }

    public function testTheDailyQuotaCoolsEveryFreeOpenRouterModelDownUntilMidnightUtc(): void
    {
        $clock = new MockClock('2026-12-02 23:00:00');
        $cooldown = new LlmCooldown(new ArrayAdapter(0, false, 0, 0, $clock), 600, $clock);
        $free = new LlmModel(LlmPlatform::OpenRouter, 'vendor/model-a:free');
        $otherFree = new LlmModel(LlmPlatform::OpenRouter, 'vendor/model-b:free');
        $paid = new LlmModel(LlmPlatform::OpenRouter, 'vendor/model-c');
        $gemini = new LlmModel(LlmPlatform::Gemini, 'flash-x');

        $cooldown->coolDownUntilMidnight($free);

        self::assertTrue($cooldown->isCoolingDown($free));
        self::assertTrue($cooldown->isCoolingDown($otherFree));
        self::assertFalse($cooldown->isCoolingDown($paid));
        self::assertFalse($cooldown->isCoolingDown($gemini));

        $clock->sleep(3599);
        self::assertTrue($cooldown->isCoolingDown($otherFree), 'still 23:59:59 UTC');
        $clock->sleep(2);
        self::assertFalse($cooldown->isCoolingDown($free), 'the quota is reset at 00:00 UTC');
        self::assertFalse($cooldown->isCoolingDown($otherFree));
    }

    public function testADailyQuotaOfAnotherModelOnlyCoolsThatModelDown(): void
    {
        $clock = new MockClock('2026-12-02 10:00:00');
        $cooldown = new LlmCooldown(new ArrayAdapter(0, false, 0, 0, $clock), 600, $clock);
        $paid = new LlmModel(LlmPlatform::OpenRouter, 'vendor/model-c');
        $free = new LlmModel(LlmPlatform::OpenRouter, 'vendor/model-a:free');

        $cooldown->coolDownUntilMidnight($paid);

        self::assertTrue($cooldown->isCoolingDown($paid));
        self::assertFalse($cooldown->isCoolingDown($free));
    }

    public function testTheMessageOfTheDailyFreeQuotaIsRecognised(): void
    {
        self::assertTrue(LlmCooldown::isDailyQuota('Rate limit exceeded. Rate limit exceeded: free-models-per-day-high-balance'));
        self::assertFalse(LlmCooldown::isDailyQuota('Rate limit exceeded. Provider returned error'));
    }
}
