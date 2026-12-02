<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Evaluation;

use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Evaluation\Exception\ImageProcessingException;
use App\TcgCardMatching\Evaluation\Manifest\ManifestEntry;
use App\TcgCardMatching\Evaluation\Statistics\PhotoOutcome;
use App\TcgCardMatching\Evaluation\Statistics\ScoredCard;
use App\TcgCardMatching\Exception\VectorizationFailedException;
use App\TcgCardMatching\Exception\VectorSearchFailedException;
use App\TcgCardMatching\Query\MatchQuery;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Asks the matcher about every photo, one embedding request per photo, and keeps the raw candidates with their scores
 * (the web cuts them at 0.85 in MatchCardUseCase, the evaluation wants to see all of them). A photo that fails is
 * recorded with its error and the run goes on; after three failures in a row the provider is taken to be down and the
 * run stops, so that it does not burn through the whole set. The matcher is MatchQueryHandler with a counting budget
 * instead of the daily cap of the web app (services.yaml).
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
    ) {
    }

    /**
     * @param list<ManifestEntry> $entries
     * @param \Closure(PhotoOutcome): void|null $onOutcome called after every photo
     *
     * @return list<PhotoOutcome> one per photo that was asked about (fewer than $entries when the run stopped early)
     */
    public function evaluate(string $directory, array $entries, ?\Closure $onOutcome = null): array
    {
        $outcomes = [];
        $failuresInARow = 0;
        foreach ($entries as $entry) {
            $outcome = $this->ask($directory . '/' . $entry->file, $entry);
            $outcomes[] = $outcome;
            if ($onOutcome instanceof \Closure) {
                $onOutcome($outcome);
            }
            $failuresInARow = $outcome->failed() ? $failuresInARow + 1 : 0;
            if ($failuresInARow >= self::MAX_CONSECUTIVE_FAILURES) {
                break;
            }
        }

        return $outcomes;
    }

    private function ask(string $path, ManifestEntry $entry): PhotoOutcome
    {
        try {
            $candidates = $this->matcher->match(new MatchQuery(null, $this->preparer->prepareDataUrl($path)));
        } catch (ImageProcessingException|VectorizationFailedException|VectorSearchFailedException $e) {
            return new PhotoOutcome($entry->file, $entry->findId, [], $e->getMessage());
        }
        usort($candidates, static fn (MatchCandidate $a, MatchCandidate $b): int => $b->score <=> $a->score);

        return new PhotoOutcome(
            $entry->file,
            $entry->findId,
            array_map(static fn (MatchCandidate $c): ScoredCard => new ScoredCard($c->tcgCard->findId, $c->score), $candidates),
        );
    }
}
