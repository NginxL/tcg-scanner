<?php

declare(strict_types=1);

namespace App\TcgCardMatching\UseCase;

final readonly class ConfirmResult
{
    public function __construct(
        public string $name,
        public string $findId,
    ) {
    }

    /**
     * @return array{tcgCard: array{name: string, findId: string}}
     */
    public function toArray(): array
    {
        return [
            'tcgCard' => [
                'name' => $this->name,
                'findId' => $this->findId,
            ],
        ];
    }
}
