<?php

declare(strict_types=1);

namespace App\Tests\User\Security;

use App\User\Entity\User;
use App\User\Security\UserChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

#[CoversClass(UserChecker::class)]
final class UserCheckerTest extends TestCase
{
    public function testUnverifiedUserIsRejectedWithClearMessage(): void
    {
        $this->expectException(CustomUserMessageAccountStatusException::class);
        $this->expectExceptionMessage('E-Mail-Adresse');

        new UserChecker()->checkPostAuth(new User()->setIsVerified(false));
    }

    public function testVerifiedUserPasses(): void
    {
        $checker = new UserChecker();
        $checker->checkPreAuth(new User()->setIsVerified(true));
        $checker->checkPostAuth(new User()->setIsVerified(true));

        $this->addToAssertionCount(1);
    }
}
