<?php

declare(strict_types=1);

namespace App\User\Validator;

use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotCompromisedPassword;

/**
 * Password policy shared by the registration form and the app:user:create command.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD | \Attribute::TARGET_PARAMETER | \Attribute::IS_REPEATABLE)]
final class StrongPassword extends Compound
{
    public const int MIN_LENGTH = 12;

    /**
     * @param array<string, mixed> $options
     * @return list<\Symfony\Component\Validator\Constraint>
     */
    #[\Override]
    protected function getConstraints(array $options): array
    {
        return [
            new NotBlank(message: 'Bitte gib ein Passwort ein.'),
            new Length(
                min: self::MIN_LENGTH,
                // max length allowed by Symfony for security reasons
                max: 4096,
                minMessage: 'Das Passwort muss mindestens {{ limit }} Zeichen lang sein.',
            ),
            // The HIBP lookup is disabled in the test environment (framework.validation.not_compromised_password).
            // skipOnError: an unreachable HIBP API must not lock out registration or user creation.
            new NotCompromisedPassword(
                message: 'Dieses Passwort wurde in einem Datenleck gefunden. Bitte wähle ein anderes.',
                skipOnError: true,
            ),
        ];
    }
}
