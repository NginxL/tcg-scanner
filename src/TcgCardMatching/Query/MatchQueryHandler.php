<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Query;

use App\Shared\TcgCard\Document\TcgCard;
use App\TcgCardMatching\Budget\RecognitionBudgetInterface;
use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Exception\ImageNotRecognisedExceptionInterface;
use App\TcgCardMatching\Exception\VectorizationFailedException;
use App\TcgCardMatching\Exception\VectorSearchFailedException;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\ValueObject\RequestedObject;
use Doctrine\ODM\MongoDB\DocumentManager;
use Psr\Log\LoggerInterface;
use Symfony\AI\Store\Document\VectorizerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class MatchQueryHandler implements CardMatcherInterface
{
    public function __construct(
        #[Autowire(service: 'ai.vectorizer.voyage')]
        private VectorizerInterface $vectorizer,
        private DocumentManager $dm,
        private LoggerInterface $logger,
        private RecognitionBudgetInterface $budget,
        private MatchPolicy $policy,
    ) {
    }

    /**
     * @return list<MatchCandidate>
     */
    public function __invoke(MatchQuery $query): array
    {
        $description = $query->prompt ?? '';

        $images = $query->images;
        $image = array_pop($images);

        // Outside the try block: a used-up budget is not a provider failure and must not be translated
        $this->budget->consume();

        try {
            $vectorized = $this->vectorizer->vectorize(RequestedObject::new($description, $image));
        } catch (ImageNotRecognisedExceptionInterface) {
            return [];
        } catch (\Throwable $e) {
            $this->logger->error('Failed to vectorize match query', [
                'exception' => $e,
            ]);

            throw VectorizationFailedException::fromPrevious('Failed to vectorize the match query', $e);
        }

        try {
            $builder = $this->dm->getRepository(TcgCard::class)
                ->createAggregationBuilder()
                ->hydrate(MatchCandidate::class);

            $builder
                ->vectorSearch()
                ->limit($this->policy->maxCandidates)
                ->numCandidates($this->policy->numCandidates())
                ->index('default')
                ->path('embeddingVector')
                ->queryVector($vectorized->getVector()->getData())
                ->project()
                ->field('_id')->expression(0)
                ->field('tcgCard')->expression('$$ROOT')
                ->field('score')->meta('vectorSearchScore');

            /** @var \Doctrine\ODM\MongoDB\Iterator\Iterator<MatchCandidate> $matches */
            $matches = $builder
                ->getAggregation()
                ->execute();

            return array_values($matches->toArray());
        } catch (\Throwable $e) {
            $this->logger->error('Vector search failed', [
                'exception' => $e,
            ]);

            throw VectorSearchFailedException::fromPrevious('The vector search failed', $e);
        }
    }

    /**
     * @return list<MatchCandidate>
     */
    public function match(MatchQuery $query): array
    {
        return $this->__invoke($query);
    }
}
