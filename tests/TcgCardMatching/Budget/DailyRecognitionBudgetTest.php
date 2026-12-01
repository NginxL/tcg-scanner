<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Budget;

use App\TcgCardMatching\Budget\DailyRecognitionBudget;
use App\TcgCardMatching\Exception\DailyRecognitionLimitReachedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

#[CoversClass(DailyRecognitionBudget::class)]
#[CoversClass(DailyRecognitionLimitReachedException::class)]
final class DailyRecognitionBudgetTest extends TestCase
{
    public function testCallsWithinTheLimitAreAccepted(): void
    {
        $budget = $this->budget(3, self::createStub(LoggerInterface::class));

        for ($i = 0; $i < 3; ++$i) {
            $budget->consume();
        }

        $this->addToAssertionCount(1);
    }

    public function testTheCallAfterTheLimitIsRefusedWithTheEndOfTheWindowAndWarnsOnce(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $budget = $this->budget(2, $logger);
        $budget->consume();
        $budget->consume();

        try {
            $budget->consume();
            self::fail('The third call exceeds the limit of two');
        } catch (DailyRecognitionLimitReachedException $e) {
            self::assertSame('The daily recognition budget is used up', $e->getMessage());
            $secondsLeft = $e->retryAfter->getTimestamp() - time();
            self::assertGreaterThan(23 * 3600, $secondsLeft);
            self::assertLessThanOrEqual(24 * 3600 + 1, $secondsLeft);
        }
    }

    #[DataProvider('disabledLimits')]
    public function testALimitBelowOneDisablesTheCap(int $limit): void
    {
        $factory = $this->createMock(RateLimiterFactoryInterface::class);
        $factory->expects(self::never())->method('create');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $budget = new DailyRecognitionBudget($factory, $limit, $logger);
        for ($i = 0; $i < 5; ++$i) {
            $budget->consume();
        }

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function disabledLimits(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }

    private function budget(int $limit, LoggerInterface $logger): DailyRecognitionBudget
    {
        $factory = new RateLimiterFactory([
            'id' => 'voyage_daily',
            'policy' => 'fixed_window',
            'limit' => $limit,
            'interval' => '1 day',
        ], new InMemoryStorage());

        return new DailyRecognitionBudget($factory, $limit, $logger);
    }
}
