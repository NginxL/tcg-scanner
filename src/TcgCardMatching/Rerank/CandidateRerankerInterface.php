<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank;

/**
 * A second opinion on the candidates of the vector search: looks at the photo again and may name the right card.
 */
interface CandidateRerankerInterface
{
    /**
     * @param string                $jpeg       the photo exactly as the scan page sent it (JPEG bytes)
     * @param list<RerankCandidate> $candidates best vector score first, at most MATCH_MAX_CANDIDATES
     */
    public function rerank(string $jpeg, array $candidates): RerankVerdict;
}
