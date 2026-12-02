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
        $cooldown = new LlmCooldown(new ArrayAdapter(), 600);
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
        $cooldown = new LlmCooldown($cache, 600);
        $model = new LlmModel(LlmPlatform::Gemini, 'flash-x');
        $cooldown->coolDown($model);

        $clock->sleep(599);
        self::assertTrue($cooldown->isCoolingDown($model));
        $clock->sleep(2);
        self::assertFalse($cooldown->isCoolingDown($model));
    }
}
