<?php

declare(strict_types=1);

namespace App\User\Console;

use App\User\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:user:verify',
    description: 'Mark an existing user as verified (e.g. when verification mails cannot be delivered)',
)]
final readonly class VerifyUserCommand
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Email address of the user')]
        string $email,
    ): int {
        $user = $this->entityManager->getRepository(User::class)->findOneBy([
            'email' => $email,
        ]);
        if (! $user instanceof User) {
            $io->error(sprintf('No user with email "%s" found.', $email));

            return Command::FAILURE;
        }

        if ($user->isVerified()) {
            $io->success(sprintf('User "%s" is already verified. Nothing to do.', $email));

            return Command::SUCCESS;
        }

        $user->setIsVerified(true);
        $this->entityManager->flush();
        $io->success(sprintf('User "%s" is now verified.', $email));

        return Command::SUCCESS;
    }
}
