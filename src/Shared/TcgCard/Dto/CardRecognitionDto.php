<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CardRecognitionDto
{
    public function __construct(
        #[Assert\NotNull]
        public CardInfoDto $cardInfo,
        #[Assert\NotNull]
        public MarketContextDto $marketContext,
        #[Assert\NotNull]
        public MetadataDto $metadata,
    ) {
    }
}
