<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Document;

use Doctrine\ODM\MongoDB\Mapping\Attribute as ODM;
use Doctrine\ODM\MongoDB\Mapping\ClassMetadata;
use Doctrine\ODM\MongoDB\Types\Type;
use Symfony\AI\Platform\Message\Content;
use Symfony\AI\Store\Document\EmbeddableDocumentInterface;
use Symfony\AI\Store\Document\Metadata;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[ODM\Document(collection: 'tcg_cards')]
#[ODM\VectorSearchIndex(
    fields: [ // @phpstan-ignore argument.type
        [
            'type' => 'vector',
            'path' => 'embeddingVector',
            'numDimensions' => 1024,
            'similarity' => ClassMetadata::VECTOR_SIMILARITY_DOT_PRODUCT,
        ],
        [
            'type' => 'filter',
            'path' => 'published',
        ],
    ],
    name: 'default',
)]
class TcgCard implements EmbeddableDocumentInterface
{
    #[ODM\Id(type: Type::UUID, strategy: 'AUTO')]
    public ?UuidV7 $id = null; // @phpstan-ignore shipmonk.publicPropertyNotReadonly

    /**
     * @param list<string> $imageUrls
     * @param list<float>|null $embeddingVector
     */
    public function __construct(
        #[ODM\Field(type: Type::STRING)]
        #[ODM\UniqueIndex]
        public readonly string $findId,
        #[ODM\Field(type: Type::STRING)] // @phpstan-ignore shipmonk.publicPropertyNotReadonly
        public string $summary,
        #[ODM\Field(type: Type::COLLECTION)]
        public readonly array $imageUrls,
        #[ODM\Field(type: Type::COLLECTION)] // @phpstan-ignore shipmonk.publicPropertyNotReadonly
        public ?array $embeddingVector = null,
    ) {
    }

    public function getId(): string
    {
        return Uuid::fromString((string) $this->id)->toString();
    }

    public function getContent(): Content\Collection
    {
        return new Content\Collection(
            new Content\Text($this->summary),
            ...array_map(
                static fn (string $imageUrl): Content\ImageUrl => new Content\ImageUrl($imageUrl),
                $this->imageUrls
            )
        );
    }

    public function getMetadata(): Metadata
    {
        return new Metadata();
    }
}
