<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Query;

use Symfony\AI\Platform\Message\Content\Image;

final readonly class MatchQuery
{
    /**
     * @var Image[]
     */
    public array $images;

    public function __construct(
        public ?string $prompt,
        ?string $imageData,
        public int $size = 20
    ) {
        $this->images = $imageData !== null ? [Image::fromDataUrl($imageData)] : [];
    }
}
