<?php

declare(strict_types=1);

namespace App\User\Security;

use App\User\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Blocks login for accounts whose email address has not been verified.
 *
 * The check runs after the credentials were verified (checkPostAuth) so that the message
 * cannot be used to probe which email addresses are registered.
 */
final class UserChecker implements UserCheckerInterface
{
    #[\Override]
    public function checkPreAuth(UserInterface $user): void
    {
    }

    #[\Override]
    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        if (! $user instanceof User) {
            return;
        }

        if (! $user->isVerified()) {
            throw new CustomUserMessageAccountStatusException('Bitte bestätige zuerst deine E-Mail-Adresse über den Link in der Bestätigungsmail.');
        }
    }
}
