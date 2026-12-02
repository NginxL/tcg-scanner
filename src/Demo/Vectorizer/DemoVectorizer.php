<?php

declare(strict_types=1);

namespace App\Demo\Vectorizer;

use App\Demo\DemoCatalog;
use App\Demo\Exception\UnknownSampleImageException;
use Symfony\AI\Platform\Message\Content\Collection;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\EmbeddableDocumentInterface;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Document\VectorizerInterface;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Replaces the Voyage vectorizer (ai.vectorizer.voyage) in the demo environment. It recognises only the bundled
 * sample images, by the SHA-256 of their bytes, and answers with the vector of that card's sample image. Everything else
 * throws, which MatchQueryHandler turns into "no candidates" (ImageNotRecognisedExceptionInterface).
 */
#[When(DemoCatalog::ENVIRONMENT)]
final readonly class DemoVectorizer implements VectorizerInterface
{
    public function __construct(
        private DemoCatalog $catalog,
    ) {
    }

    /**
     * @param string|\Stringable|EmbeddableDocumentInterface|array<string|\Stringable>|array<EmbeddableDocumentInterface> $values
     * @param array<string, mixed> $options
     *
     * @return VectorDocumentInterface|array<VectorDocumentInterface>
     *
     * @phpstan-return (
     *     $values is string|\Stringable ? never : (
     *         $values is EmbeddableDocumentInterface ? VectorDocumentInterface : (
     *             $values is array<string|\Stringable> ? never : array<VectorDocumentInterface>
     *         )
     *     )
     * )
     */
    #[\Override]
    public function vectorize(string|\Stringable|EmbeddableDocumentInterface|array $values, array $options = []): VectorDocumentInterface|array
    {
        if ($values instanceof EmbeddableDocumentInterface) {
            return $this->vectorizeDocument($values);
        }

        if (\is_array($values)) {
            $vectors = [];
            foreach ($values as $value) {
                if (! $value instanceof EmbeddableDocumentInterface) {
                    throw new UnknownSampleImageException('Demo mode vectorizes only images of the sample cards.');
                }

                $vectors[] = $this->vectorizeDocument($value);
            }

            return $vectors;
        }

        throw new UnknownSampleImageException('Demo mode vectorizes only images of the sample cards, not text.');
    }

    private function vectorizeDocument(EmbeddableDocumentInterface $document): VectorDocument
    {
        $collection = $document->getContent();
        if (! $collection instanceof Collection) {
            throw new UnknownSampleImageException('Demo mode vectorizes only images of the sample cards, not text.');
        }

        foreach ($collection->getContent() as $content) {
            if (! $content instanceof Image) {
                continue;
            }

            $card = $this->catalog->findByImageBytes($content->asBinary());
            if ($card instanceof \App\Demo\DemoCard) {
                return new VectorDocument($document->getId(), new Vector($card->queryVector()), $document->getMetadata());
            }
        }

        throw new UnknownSampleImageException('Demo mode recognises only the sample cards.');
    }
}
