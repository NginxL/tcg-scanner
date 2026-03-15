<?php

namespace App\Shared\TcgCard\Document;

use Doctrine\ODM\MongoDB\Mapping\Annotations as ODM;
use Doctrine\ODM\MongoDB\Mapping\ClassMetadata;
use Doctrine\ODM\MongoDB\Types\Type;
use Symfony\AI\Platform\Message\Content;
use Symfony\AI\Store\Document\EmbeddableDocumentInterface;
use Symfony\AI\Store\Document\Metadata;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[ODM\Document(collection: 'tcg_cards')]
#[ODM\VectorSearchIndex(
    fields: [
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
    public ?UuidV7 $id;

    public function __construct(
        #[ODM\Field(type: Type::STRING)]
        #[ODM\UniqueIndex]
        public readonly string $findId,
        #[ODM\Field(type: Type::STRING)]
        public string          $summary,
        #[ODM\Field(type: Type::COLLECTION)]
        public readonly array  $imageUrls,
        #[ODM\Field(type: Type::COLLECTION)]
        public ?array          $embeddingVector = null,
    ) {
    }

    public function getId(): string
    {
        return Uuid::fromString($this->id)->toString();
    }

    public function getContent(): string|object
    {
        return new Content\Collection(
            new Content\Text($this->summary),
            ...array_map(
                fn (string $imageUrl) => new Content\ImageUrl($imageUrl),
                $this->imageUrls
            )
        );
    }

    public function getMetadata(): Metadata
    {
        return new Metadata();
    }
}
