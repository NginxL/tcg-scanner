<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Query;

use App\Shared\Resilience\CircuitBreaker;
use App\Shared\Resilience\RetryableOperation;
use App\Shared\TcgCard\Document\TcgCard;
use App\TcgCardMatching\CardMatcherInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Document\MatchQueryResult;
use App\TcgCardMatching\Exception\VectorizationFailedException;
use App\TcgCardMatching\Exception\VectorSearchFailedException;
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
        #[Autowire(service: 'circuit_breaker.voyage_ai')]
        private CircuitBreaker $circuitBreaker,
        private RetryableOperation $retry,
    ) {
    }

    public function __invoke(MatchQuery $command): MatchQueryResult
    {
        $description = $command->prompt ?? '';

        $images = $command->images;
        $image = array_pop($images);

        try {
            $vectorized = $this->circuitBreaker->call(
                fn (): mixed => $this->retry->execute(
                    fn (): mixed => $this->vectorizer->vectorize(RequestedObject::new($description, $image))
                )
            );
        } catch (\Throwable $e) {
            $this->logger->error('Failed to vectorize match query', [
                'exception' => $e->getMessage(),
            ]);
            throw VectorizationFailedException::fromPrevious('Vectorization failed: ' . $e->getMessage(), $e);
        }

        try {
            $builder = $this->dm->getRepository(TcgCard::class)
                ->createAggregationBuilder()
                ->hydrate(MatchCandidate::class);

            $builder
                ->vectorSearch()
                ->limit(10)
                ->numCandidates(200)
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

            $result = new MatchQueryResult($description, ...array_values($matches->toArray()));

            $this->dm->persist($result);
            $this->dm->flush();

            return $result;
        } catch (\Throwable $e) {
            $this->logger->error('Vector search failed', [
                'exception' => $e->getMessage(),
            ]);
            throw VectorSearchFailedException::fromPrevious('Vector search failed: ' . $e->getMessage(), $e);
        }
    }

    public function match(MatchQuery $query): MatchQueryResult
    {
        return $this->__invoke($query);
    }
}
