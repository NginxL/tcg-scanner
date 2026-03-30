<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class MetadataDto
{
    public function __construct(
        #[Assert\Range(min: 0, max: 1)]
        public float $confidenceOverall,
        #[Assert\Range(min: 0, max: 1)]
        public float $confidenceCardNumber,

        /**
         * @var list<string>
         */
        public array $potentialErrors = [],
    ) {
    }
}
