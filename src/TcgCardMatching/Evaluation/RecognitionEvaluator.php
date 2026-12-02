<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation;

use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Evaluation\Exception\CacheFailedException;
use App\TcgCardMatching\Evaluation\Exception\ImageProcessingException;
use App\TcgCardMatching\Evaluation\Manifest\ManifestEntry;
use App\TcgCardMatching\Evaluation\Statistics\PhotoOutcome;
use App\TcgCardMatching\Evaluation\Statistics\ScoredCard;
use App\TcgCardMatching\Exception\VectorizationFailedException;
use App\TcgCardMatching\Exception\VectorSearchFailedException;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Query\MatchQuery;
use App\TcgCardMatching\Rerank\RerankCandidate;
use App\TcgCardMatching\Rerank\RerankVerdict;
use App\TcgCardMatching\Rerank\SecondOpinion;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Asks the matcher about every photo, one embedding request per photo, and keeps the raw candidates with their scores
 * (the web cuts them at 0.85 in MatchCardUseCase, the evaluation wants to see all of them). A photo that fails is
 * recorded with its error and the run goes on; after three failures in a row the provider is taken to be down and the
 * run stops, so that it does not burn through the whole set. The matcher is MatchQueryHandler with a counting budget
 * instead of the daily cap of the web app (services.yaml).
 *
 * With a CandidateCache a photo that was answered before makes no call. With a SecondOpinion it is asked under the
 * rule of the web (MatchCardUseCase): only for photos whose shown candidates are not clear, and the verdict is kept
 * in the outcome.
 */
final readonly class RecognitionEvaluator
{
    /**
     * How many candidates the evaluation asks the vector search for: the upper bound of --top. It is independent of the
     * web's MATCH_MAX_CANDIDATES (see app.evaluation_match_policy in config/services.yaml).
     */
    public const int CANDIDATES = 10;

    public const int MAX_CONSECUTIVE_FAILURES = 3;

    public function __construct(
        #[Autowire(service: 'app.evaluation_matcher')]
        private CardMatcherInterface $matcher,
        private PhotoPreparer $preparer,
        private MatchPolicy $policy,
        private TcgCardRepositoryInterface $cards,
    ) {
    }

    /**
     * @param list<ManifestEntry> $entries
     *
     * @return list<PhotoOutcome> one per photo that was asked about (fewer than $entries when the run stopped early)
     */
    public function evaluate(string $directory, array $entries, EvaluationOptions $options = new EvaluationOptions()): array
    {
        $outcomes = [];
        $failuresInARow = 0;
        foreach ($entries as $entry) {
            $outcome = $this->ask($directory . '/' . $entry->file, $entry, $options);
            $outcomes[] = $outcome;
            if ($options->onOutcome instanceof \Closure) {
                ($options->onOutcome)($outcome);
            }
            $failuresInARow = $outcome->failed() ? $failuresInARow + 1 : 0;
            if ($failuresInARow >= self::MAX_CONSECUTIVE_FAILURES) {
                break;
            }
        }

        return $outcomes;
    }

    /**
     * How many paid calls a run would make: the photos that are not in the cache, each distinct photo once (the first
     * answer is cached for a copy of it). A photo that cannot be prepared makes no call (it fails before).
     *
     * @param list<ManifestEntry> $entries
     */
    public function paidCalls(string $directory, array $entries, ?CandidateCache $cache): int
    {
        if (! $cache instanceof CandidateCache) {
            return \count($entries);
        }
        $uncached = [];
        foreach ($entries as $entry) {
            try {
                $jpeg = $this->preparer->prepare($directory . '/' . $entry->file);
                $uncached[hash('sha256', $jpeg)] = ! $cache->has($jpeg);
            } catch (ImageProcessingException) {
                // no call: the photo fails at the evaluation
            }
        }

        return \count(array_filter($uncached));
    }

    private function ask(string $path, ManifestEntry $entry, EvaluationOptions $options): PhotoOutcome
    {
        try {
            $jpeg = $this->preparer->prepare($path);
            $candidates = $this->candidates($jpeg, $options->cache);
        } catch (ImageProcessingException|VectorizationFailedException|VectorSearchFailedException $e) {
            return new PhotoOutcome($entry->file, $entry->findId, [], $e->getMessage());
        }
        $outcome = new PhotoOutcome($entry->file, $entry->findId, $candidates);
        $verdict = $options->secondOpinion instanceof SecondOpinion ? $this->secondOpinion($options->secondOpinion, $jpeg, $candidates) : null;

        return $verdict instanceof RerankVerdict ? new PhotoOutcome($entry->file, $entry->findId, $candidates, null, $verdict) : $outcome;
    }

    /**
     * @return list<ScoredCard> best score first
     */
    private function candidates(string $jpeg, ?CandidateCache $cache): array
    {
        $cached = $cache?->get($jpeg);
        if ($cached !== null) {
            return $cached;
        }
        $matches = $this->matcher->match(new MatchQuery(null, $this->preparer->dataUrl($jpeg)));
        usort($matches, static fn (MatchCandidate $a, MatchCandidate $b): int => $b->score <=> $a->score);
        $candidates = array_map(static fn (MatchCandidate $c): ScoredCard => new ScoredCard($c->tcgCard->findId, $c->score), $matches);
        try {
            $cache?->put($jpeg, $candidates);
        } catch (CacheFailedException) {
            // the answer is used anyway; only the next run pays for it again
        }

        return $candidates;
    }

    /**
     * The rule of the web: the candidates it would show, asked only when they are not clear.
     *
     * @param list<ScoredCard> $candidates
     */
    private function secondOpinion(SecondOpinion $opinion, string $jpeg, array $candidates): ?RerankVerdict
    {
        $shown = array_values(array_filter($candidates, fn (ScoredCard $c): bool => $this->policy->isShown($c->score)));
        $shown = \array_slice($shown, 0, $this->policy->maxCandidates);
        if ($shown === []) {
            return null;
        }
        $clear = $this->policy->shouldAutoSave($shown[0]->score, ($shown[1] ?? null)?->score);

        return $clear ? null : $opinion->ask($jpeg, $this->rerankCandidates($shown), false);
    }

    /**
     * @param list<ScoredCard> $shown
     *
     * @return list<RerankCandidate> the shown cards that have a row in the database, best first
     */
    private function rerankCandidates(array $shown): array
    {
        $cards = [];
        foreach ($this->cards->findBy([
            'findId' => array_map(static fn (ScoredCard $c): string => $c->findId, $shown),
        ]) as $card) {
            $cards[$card->getFindId()?->value() ?? ''] = $card;
        }
        $candidates = [];
        foreach ($shown as $scored) {
            $card = $cards[$scored->findId] ?? null;
            if ($card !== null) {
                $candidates[] = new RerankCandidate($scored->findId, $card->getName() ?? '', $card->getImage(), $scored->score);
            }
        }

        return $candidates;
    }
}
