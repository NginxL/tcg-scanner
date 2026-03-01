<?php

namespace App\TcgCardMatching\Query;

use Symfony\AI\Platform\Message\Content\Image;

final readonly class MatchQuery
{
    /**
     * @var Image[]
     */
    public array $images;
    public int $size;
    public function __construct(public ?string $prompt, ?string $imageData, int $size = 20)
    {
        $this->images = $imageData ? [Image::fromDataUrl($imageData)] : [];
        $this->size = $size;
    }
}
