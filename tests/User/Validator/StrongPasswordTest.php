<?php

declare(strict_types=1);

namespace App\Tests\User\Validator;

use App\User\Validator\StrongPassword;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[CoversClass(StrongPassword::class)]
final class StrongPasswordTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function passwordProvider(): iterable
    {
        yield 'empty' => ['', false];
        yield 'eleven characters' => ['abcdefghijk', false];
        yield 'twelve characters' => ['abcdefghijkl', true];
        yield 'long passphrase' => ['correct horse battery staple', true];
    }

    #[DataProvider('passwordProvider')]
    public function testPasswordLengthPolicy(string $password, bool $valid): void
    {
        self::bootKernel();
        $validator = self::getContainer()->get(ValidatorInterface::class);
        \assert($validator instanceof ValidatorInterface);

        // NotCompromisedPassword is disabled in the test env (framework.validation.not_compromised_password: false)
        self::assertSame($valid, $validator->validate($password, new StrongPassword())->count() === 0);
    }
}
