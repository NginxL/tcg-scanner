<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Dto;

use App\Shared\TcgCard\Dto\CardRecognitionDto;

final readonly class AnalysisResult
{
    private function __construct(
        private ?CardRecognitionDto $dto,
        private bool $degraded,
        private string $reason,
    ) {
    }

    public static function success(CardRecognitionDto $dto): self
    {
        return new self($dto, false, '');
    }

    public static function degraded(string $reason): self
    {
        return new self(null, true, $reason);
    }

    public function isDegraded(): bool
    {
        return $this->degraded;
    }

    public function getDto(): ?CardRecognitionDto
    {
        return $this->dto;
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
