<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation;

use App\TcgCardMatching\Budget\RecognitionBudgetInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The budget of the evaluation command: it never refuses (the daily cap protects the web app, an evaluation is a
 * deliberate run of the operator, like ai:store:vectorize), but it counts the paid requests that were really started,
 * so the command can report how many calls it made. Excluded from the autoloaded services: with a second budget in the
 * container the interface would no longer have one implementation to autowire. See services.yaml for how it is used.
 */
#[Exclude]
final class CountingRecognitionBudget implements RecognitionBudgetInterface
{
    private int $calls = 0;

    #[\Override]
    public function consume(): void
    {
        ++$this->calls;
    }

    public function calls(): int
    {
        return $this->calls;
    }
}
