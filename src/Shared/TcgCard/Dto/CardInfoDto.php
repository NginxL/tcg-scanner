<?php

declare(strict_types=1);

namespace App\Shared\TcgCard\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CardInfoDto
{
    public function __construct(
        #[Assert\NotBlank]
        public string $name,
        #[Assert\NotBlank]
        public string $setCode,
        #[Assert\NotBlank]
        public string $cardNumber,
        #[Assert\NotBlank]
        public string $rarity,
        #[Assert\NotBlank]
        #[Assert\Length(exactly: 2)]
        public string $language,
    ) {
    }
}
