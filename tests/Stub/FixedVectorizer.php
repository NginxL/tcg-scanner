<?php

declare(strict_types=1);

namespace App\Tests\Stub;

use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\EmbeddableDocumentInterface;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Document\VectorizerInterface;

/**
 * Returns a deterministic 1024-dim unit vector for every input.
 * Seeding MongoDB with the same vector guarantees dot-product score ≈ 1.0 in tests.
 */
final class FixedVectorizer implements VectorizerInterface
{
    /**
     * @return list<float>
     */
    public static function vectorData(): array
    {
        $data = array_fill(0, 1024, 0.0);
        $data[0] = 1.0;

        return $data;
    }

    /**
     * @param string|\Stringable|EmbeddableDocumentInterface|array<string|\Stringable>|array<EmbeddableDocumentInterface> $values
     * @param array<string, mixed> $options
     *
     * @return Vector|VectorDocumentInterface|array<Vector>|array<VectorDocumentInterface>
     *
     * @phpstan-return (
     *     $values is string|\Stringable ? Vector : (
     *         $values is EmbeddableDocumentInterface ? VectorDocumentInterface : (
     *             $values is array<string|\Stringable> ? array<Vector> : array<VectorDocumentInterface>
     *         )
     *     )
     * )
     */
    public function vectorize(
        string|\Stringable|EmbeddableDocumentInterface|array $values,
        array $options = [],
    ): Vector|VectorDocumentInterface|array {
        $vector = new Vector(self::vectorData());

        if ($values instanceof EmbeddableDocumentInterface) {
            return new VectorDocument(id: 'stub', vector: $vector, metadata: new Metadata());
        }

        if (is_array($values)) {
            return array_map(
                fn (string|\Stringable|EmbeddableDocumentInterface $v): \Symfony\AI\Store\Document\VectorDocument|\Symfony\AI\Platform\Vector\Vector => $v instanceof EmbeddableDocumentInterface
                    ? new VectorDocument(id: 'stub', vector: $vector, metadata: new Metadata())
                    : $vector,
                $values,
            );
        }

        return $vector;
    }
}
