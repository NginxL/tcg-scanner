<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation;

use App\TcgCardMatching\Evaluation\Statistics\PhotoOutcome;
use App\TcgCardMatching\Rerank\SecondOpinion;

/**
 * What a run of RecognitionEvaluator may use besides the matcher: the answer cache, a second opinion and a hook that
 * is called after every photo.
 */
final readonly class EvaluationOptions
{
    /**
     * @param \Closure(PhotoOutcome): void|null $onOutcome
     */
    public function __construct(
        public ?CandidateCache $cache = null,
        public ?SecondOpinion $secondOpinion = null,
        public ?\Closure $onOutcome = null,
    ) {
    }
}
