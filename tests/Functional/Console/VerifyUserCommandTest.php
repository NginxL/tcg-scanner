<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\User\Console\VerifyUserCommand;
use App\User\Entity\User;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(VerifyUserCommand::class)]
final class VerifyUserCommandTest extends KernelTestCase
{
    private const string EMAIL = 'cli-verify@example.com';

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

    public function testVerifiesUnverifiedUser(): void
    {
        $this->createUser(false);
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute([
            'email' => self::EMAIL,
        ]));
        self::assertTrue($this->findUser()?->isVerified());
    }

    public function testAlreadyVerifiedUserIsNoOp(): void
    {
        $this->createUser(true);
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute([
            'email' => self::EMAIL,
        ]));
        self::assertStringContainsString('already verified', $tester->getDisplay());
    }

    public function testUnknownUserFails(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute([
            'email' => self::EMAIL,
        ]));
        self::assertStringContainsString('No user', $tester->getDisplay());
    }

    private function tester(): CommandTester
    {
        $kernel = self::$kernel;
        \assert($kernel instanceof \Symfony\Component\HttpKernel\KernelInterface);

        return new CommandTester(new Application($kernel)->find('app:user:verify'));
    }

    private function createUser(bool $verified): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $user = new User();
        $user->setEmail(new Email(self::EMAIL));
        $user->setPassword('x');
        $user->setIsVerified($verified);
        $em->persist($user);
        $em->flush();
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
