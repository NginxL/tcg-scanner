<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Query;

use App\Shared\TcgCard\Document\TcgCard;
use Psr\Log\LoggerInterface;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Document\MatchQueryResult;
use App\TcgCardMatching\ValueObject\RequestedObject;
use Doctrine\ODM\MongoDB\DocumentManager;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Store\Document\VectorizerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class MatchQueryHandler
{
    public function __construct(
        #[Autowire(service: 'ai.traceable_platform.vertexai')]
        private PlatformInterface   $openAi,
        #[Autowire(service: 'ai.vectorizer.voyage')]
        private VectorizerInterface $vectorizer,
        private DocumentManager     $dm,
        private LoggerInterface     $logger,
    ) {}

    public function __invoke(MatchQuery $command): MatchQueryResult
    {
        $description = $command->prompt ?? '';

        $images = $command->images;
        $image = array_pop($images);

        if ($image) {
                //$messages = new MessageBag(
                //    Message::forSystem('You are an tcg analyzer bot that helps identify tcg cards in images.'),
                //    Message::ofUser(
                //        'Describe the tcg card in the foreground, ignoring the background or the person holding it. Try to focus primarily on the tcg card, especially card number, set and color.',
                //        $image
                //    ),
                //);
                //$result = $this->openAi->invoke('gemini-2.5-flash-lite', $messages);
                //$description = $result->asText();
        }

        /** @var VectorizerInterface $vectorizer */
        try {
            $vectorized = $this->vectorizer->vectorize(RequestedObject::new($description, $image));
        } catch (\Throwable $e) {
            $this->logger->error('Failed to vectorize match query', ['exception' => $e->getMessage()]);
            throw new \RuntimeException('Vectorization failed: ' . $e->getMessage(), 0, $e);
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
                ->queryVector($vectorized->vector->getData())
                ->project()
                ->field('_id')->expression(0)
                ->field('tcgCard')->expression('$$ROOT')
                ->field('score')->meta('vectorSearchScore');
            $matches = $builder
                ->getAggregation()
                ->execute();

            $result = new MatchQueryResult($description, ...$matches->toArray());

            $this->dm->persist($result);
            $this->dm->flush();

            return $result;
        } catch (\Throwable $e) {
            $this->logger->error('Vector search failed', ['exception' => $e->getMessage()]);
            throw new \RuntimeException('Vector search failed: ' . $e->getMessage(), 0, $e);
        }
    }
}
