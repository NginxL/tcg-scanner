<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Budget;

use App\TcgCardMatching\Budget\UnlimitedRecognitionBudget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(UnlimitedRecognitionBudget::class)]
final class UnlimitedRecognitionBudgetTest extends TestCase
{
    public function testItNeverRefuses(): void
    {
        $budget = new UnlimitedRecognitionBudget();
        for ($i = 0; $i < 10_000; ++$i) {
            $budget->consume();
        }

        $this->addToAssertionCount(1);
    }
}
