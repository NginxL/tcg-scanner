<?php

declare(strict_types=1);

namespace App\TcgCardMatching\UseCase;

final readonly class ConfirmResult
{
    public function __construct(
        public string $name,
        public string $findId,
        public int $quantity,
    ) {
    }

    /**
     * @return array{tcgCard: array{name: string, findId: string, quantity: int}}
     */
    public function toArray(): array
    {
        return [
            'tcgCard' => [
                'name' => $this->name,
                'findId' => $this->findId,
                'quantity' => $this->quantity,
            ],
        ];
    }
}
