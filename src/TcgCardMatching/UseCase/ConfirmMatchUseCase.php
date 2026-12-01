<?php

declare(strict_types=1);

namespace App\TcgCardMatching\UseCase;

use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\User\Entity\User;
use App\User\Repository\CollectionEntryRepositoryInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ConfirmMatchUseCase
{
    public function __construct(
        private TcgCardRepositoryInterface $tcgCardRepository,
        private CollectionEntryRepositoryInterface $collection,
    ) {
    }

    public function __invoke(string $findId, User $user): ConfirmResult
    {
        $tcgCard = $this->tcgCardRepository->findOneBy([
            'findId' => $findId,
        ]);
        if ($tcgCard === null) {
            throw new NotFoundHttpException('Card not found');
        }

        // A card that is already in the collection gets one more copy
        $quantity = $this->collection->add($user, $tcgCard);

        return new ConfirmResult(
            $tcgCard->getName() ?? '',
            $tcgCard->getFindId()?->value() ?? '',
            $quantity,
        );
    }
}
