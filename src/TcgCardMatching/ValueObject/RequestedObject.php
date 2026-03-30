<?php

declare(strict_types=1);

namespace App\TcgCardMatching\ValueObject;

use Symfony\AI\Platform\Message\Content\Collection;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Store\Document\EmbeddableDocumentInterface;
use Symfony\AI\Store\Document\Metadata;
use Symfony\Component\Uid\UuidV7;

final readonly class RequestedObject implements EmbeddableDocumentInterface
{
    /**
     * @var list<Image>
     */
    private array $images;

    public function __construct(
        private UuidV7 $uuid,
        private Text $description,
        Image ...$images
    ) {
        $this->images = array_values($images);
    }

    public static function new(string $description, ?Image $image): self
    {
        $images = $image instanceof \Symfony\AI\Platform\Message\Content\Image ? [$image] : [];
        return new self(
            UuidV7::v7(),
            new Text($description),
            ...$images,
        );
    }

    public function getId(): string
    {
        return $this->uuid->toString();
    }

    public function getContent(): Collection
    {
        return new Collection(
            $this->description,
            ...$this->images,
        );
    }

    public function getMetadata(): Metadata
    {
        return new Metadata();
    }
}
