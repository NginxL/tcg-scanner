<?php

declare(strict_types=1);

namespace App\TcgCardMatching\UseCase;

use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\User\Entity\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ConfirmMatchUseCase
{
    public function __construct(
        private TcgCardRepositoryInterface $tcgCardRepository,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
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

        $user->addCard($tcgCard);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            $this->logger->info('Card already in collection, treating as success', [
                'findId' => $findId,
                'userId' => $user->getId(),
            ]);
        }

        return new ConfirmResult(
            $tcgCard->getName() ?? '',
            $tcgCard->getFindId()?->value() ?? '',
        );
    }
}
