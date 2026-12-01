<?php

declare(strict_types=1);

namespace App\User\Console;

use App\User\Entity\User;
use App\User\Validator\StrongPassword;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Constraints\Email as EmailConstraint;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand(
    name: 'app:user:create',
    description: 'Create a verified user (password is asked interactively unless --password is given)',
)]
final readonly class CreateUserCommand
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private ValidatorInterface $validator,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Email address of the new user')]
        string $email,
        #[Option(description: 'Password (visible in the process list; prefer the interactive prompt)')]
        ?string $password = null,
    ): int {
        $problems = $this->validateEmail($email);
        if ($problems !== []) {
            $io->error($problems);

            return Command::FAILURE;
        }

        $plainPassword = $password ?? $io->askHidden('Password (input is hidden)');
        $problems = $this->violationMessages($this->validator->validate($plainPassword, new StrongPassword()));
        if ($problems !== []) {
            $io->error($problems);

            return Command::FAILURE;
        }

        $user = new User();
        $normalizedEmail = new Email($email);
        $user->setEmail($normalizedEmail);
        \assert(\is_string($plainPassword));
        $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));
        $user->setIsVerified(true);

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success(sprintf('User "%s" created and marked as verified.', $normalizedEmail->value()));

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function validateEmail(string $email): array
    {
        $violations = $this->validator->validate($email, new EmailConstraint());
        if (\count($violations) === 0 && $this->userExists($email)) {
            return ['A user with this email address already exists.'];
        }

        return $this->violationMessages($violations);
    }

    private function userExists(string $email): bool
    {
        return $this->entityManager->getRepository(User::class)->findOneBy([
            'email' => $email,
        ]) instanceof User;
    }

    /**
     * @return list<string>
     */
    private function violationMessages(ConstraintViolationListInterface $violations): array
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        return $messages;
    }
}
