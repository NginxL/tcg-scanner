<?php

declare(strict_types=1);

namespace App\Demo;

/**
 * The login of the demo environment (created by app:demo:seed, shown on the login page and printed by "make demo").
 * Publicly documented on purpose: the demo environment holds only invented data.
 */
final class DemoAccount
{
    public const string EMAIL = 'demo@example.com';

    // Satisfies the 12 character policy of App\User\Validator\StrongPassword.
    public const string PASSWORD = 'demo-password-2026';
}
