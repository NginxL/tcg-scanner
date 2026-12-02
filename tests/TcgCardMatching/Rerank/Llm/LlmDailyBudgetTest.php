<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Rerank\Llm;

use App\TcgCardMatching\Rerank\Llm\LlmDailyBudget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

#[CoversClass(LlmDailyBudget::class)]
final class LlmDailyBudgetTest extends TestCase
{
    public function testTheCallAfterTheLimitIsRefused(): void
    {
        $budget = new LlmDailyBudget($this->factory(2), 2);

        self::assertTrue($budget->tryConsume());
        self::assertTrue($budget->tryConsume());
        self::assertFalse($budget->tryConsume());
    }

    public function testALimitBelowOneDisablesTheCap(): void
    {
        $factory = $this->createMock(RateLimiterFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $budget = new LlmDailyBudget($factory, 0);

        for ($i = 0; $i < 5; ++$i) {
            self::assertTrue($budget->tryConsume());
        }
    }

    private function factory(int $limit): RateLimiterFactory
    {
        return new RateLimiterFactory([
            'id' => 'llm_daily',
            'policy' => 'fixed_window',
            'limit' => $limit,
            'interval' => '1 day',
        ], new InMemoryStorage());
    }
}
