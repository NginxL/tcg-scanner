<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Budget;

use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Demo mode recognises the sample cards locally without any paid call, so nothing is counted.
 */
#[When('demo')]
final readonly class UnlimitedRecognitionBudget implements RecognitionBudgetInterface
{
    #[\Override]
    public function consume(): void
    {
    }
}
