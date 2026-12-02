<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Console;

use App\TcgCardMatching\Evaluation\EvaluationOptions;
use App\TcgCardMatching\Evaluation\Manifest\ManifestEntry;
use Symfony\Component\Console\Helper\ProgressBar;

/**
 * What one run of app:recognition:evaluate works on: the photos, the options of the evaluator and the progress bar.
 */
final readonly class RunInput
{
    /**
     * @param list<ManifestEntry> $entries
     */
    public function __construct(
        public string $directory,
        public array $entries,
        public EvaluationOptions $options,
        public ProgressBar $progress,
    ) {
    }
}
