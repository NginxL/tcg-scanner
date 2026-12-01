<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\User\Console\CreateUserCommand;
use App\User\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[CoversClass(CreateUserCommand::class)]
final class CreateUserCommandTest extends KernelTestCase
{
    private const string EMAIL = 'cli-created@example.com';

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->removeUser();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeUser();
        parent::tearDown();
    }

    public function testCreatesVerifiedUserWithHashedPassword(): void
    {
        $tester = $this->tester();
        $status = $tester->execute([
            'email' => self::EMAIL,
            '--password' => 'a long enough password',
        ]);

        self::assertSame(Command::SUCCESS, $status);
        $user = $this->findUser();
        self::assertInstanceOf(User::class, $user);
        self::assertTrue($user->isVerified());
        self::assertNotSame('a long enough password', $user->getPassword());
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        \assert($hasher instanceof UserPasswordHasherInterface);
        self::assertTrue($hasher->isPasswordValid($user, 'a long enough password'));
    }

    public function testAsksForPasswordInteractively(): void
    {
        $tester = $this->tester();
        $tester->setInputs(['an interactive passphrase']);
        $status = $tester->execute([
            'email' => self::EMAIL,
        ]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertInstanceOf(User::class, $this->findUser());
    }

    public function testRejectsShortPassword(): void
    {
        $status = $this->tester()->execute([
            'email' => self::EMAIL,
            '--password' => 'short',
        ]);

        self::assertSame(Command::FAILURE, $status);
        self::assertNull($this->findUser());
    }

    public function testRejectsInvalidEmail(): void
    {
        $status = $this->tester()->execute([
            'email' => 'not-an-email',
            '--password' => 'a long enough password',
        ]);

        self::assertSame(Command::FAILURE, $status);
    }

    public function testRejectsDuplicateEmail(): void
    {
        $tester = $this->tester();
        $tester->execute([
            'email' => self::EMAIL,
            '--password' => 'a long enough password',
        ]);
        $status = $tester->execute([
            'email' => self::EMAIL,
            '--password' => 'another long password',
        ]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('already exists', $tester->getDisplay());
    }

    private function tester(): CommandTester
    {
        $kernel = self::$kernel;
        \assert($kernel instanceof \Symfony\Component\HttpKernel\KernelInterface);
        $application = new Application($kernel);

        return new CommandTester($application->find('app:user:create'));
    }

    private function findUser(): ?User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->clear();

        return $em->getRepository(User::class)->findOneBy([
            'email' => self::EMAIL,
        ]);
    }

    private function removeUser(): void
    {
        $user = $this->findUser();
        if ($user instanceof User) {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            \assert($em instanceof EntityManagerInterface);
            $em->remove($user);
            $em->flush();
        }
    }
}
