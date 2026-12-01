<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Budget;

use App\TcgCardMatching\Exception\DailyRecognitionLimitReachedException;

/**
 * Cost brake for paid recognition calls made through the web app: one unit per embedding request.
 */
interface RecognitionBudgetInterface
{
    /**
     * Takes one unit, call it right before the paid request is made.
     *
     * @throws DailyRecognitionLimitReachedException when the budget of the current day is used up
     */
    public function consume(): void;
}
