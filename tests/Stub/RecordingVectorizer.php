<?php

declare(strict_types=1);

namespace App\Tests\Stub;

use App\Shared\TcgCard\Document\TcgCard;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\EmbeddableDocumentInterface;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Document\VectorizerInterface;

/**
 * Vectorizes lists of cards, records the size of every call and can fail on one of them.
 */
final class RecordingVectorizer implements VectorizerInterface
{
    /**
     * @var list<int>
     */
    private array $chunkSizes = [];

    public function __construct(
        private readonly ?int $failOnCall = null,
    ) {
    }

    /**
     * @return list<int>
     */
    public function chunkSizes(): array
    {
        return $this->chunkSizes;
    }

    public function vectorize(
        string|\Stringable|EmbeddableDocumentInterface|array $values,
        array $options = [],
    ): Vector|VectorDocumentInterface|array {
        $data = array_fill(0, 1024, 0.0);
        if (! \is_array($values)) {
            return $values instanceof TcgCard
                ? new VectorDocument($values->getId(), new Vector($data), new Metadata())
                : new Vector($data);
        }

        $this->chunkSizes[] = \count($values);
        if ($this->failOnCall === \count($this->chunkSizes)) {
            throw new \RuntimeException('API quota exhausted');
        }

        $documents = [];
        foreach ($values as $card) {
            \assert($card instanceof TcgCard);
            $documents[] = new VectorDocument($card->getId(), new Vector($data), new Metadata());
        }

        return $documents;
    }
}
