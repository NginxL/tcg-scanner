<?php

declare(strict_types=1);

namespace App\Tests\Integration\User;

use App\User\Entity\User;
use App\User\Repository\UserRepository;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(UserRepository::class)]
#[UsesClass(User::class)]
#[UsesClass(Email::class)]
final class UserRepositoryTest extends KernelTestCase
{
    private const string EMAIL = 'repo-user@example.com';

    private EntityManagerInterface $em;

    private UserRepository $repository;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $this->em = $em;
        $repository = $em->getRepository(User::class);
        \assert($repository instanceof UserRepository);
        $this->repository = $repository;
        $this->deleteUser();

        $user = new User()->setEmail(new Email(self::EMAIL))->setPassword('old-hash');
        $this->em->persist($user);
        $this->em->flush();
        $this->em->clear();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteUser();
        parent::tearDown();
    }

    public function testLoginIdentifierIsMatchedCaseInsensitivelyAndTrimmed(): void
    {
        foreach ([self::EMAIL, 'Repo-User@Example.COM', '  repo-user@example.com  '] as $identifier) {
            $user = $this->repository->loadUserByIdentifier($identifier);

            self::assertInstanceOf(User::class, $user, $identifier);
            self::assertSame(self::EMAIL, $user->getUserIdentifier());
        }
    }

    public function testUnknownIdentifierLoadsNothing(): void
    {
        self::assertNull($this->repository->loadUserByIdentifier('nobody@example.com'));
    }

    public function testFindOneByEmailFindsTheAccountOfThatAddressOnly(): void
    {
        self::assertSame(self::EMAIL, $this->repository->findOneByEmail(new Email('REPO-USER@example.com'))?->getUserIdentifier());
        self::assertNull($this->repository->findOneByEmail(new Email('nobody@example.com')));
    }

    public function testUpgradePasswordStoresTheNewHash(): void
    {
        $user = $this->repository->findOneByEmail(new Email(self::EMAIL));
        self::assertInstanceOf(User::class, $user);

        $this->repository->upgradePassword($user, 'new-hash');
        $this->em->clear();

        self::assertSame('new-hash', $this->repository->findOneByEmail(new Email(self::EMAIL))?->getPassword());
    }

    public function testUpgradePasswordRefusesForeignUserClasses(): void
    {
        $this->expectException(UnsupportedUserException::class);
        $this->expectExceptionMessage(InMemoryUser::class);

        $this->repository->upgradePassword(new InMemoryUser('someone', 'hash'), 'new-hash');
    }

    private function deleteUser(): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM "user" WHERE email = :email', [
            'email' => self::EMAIL,
        ]);
    }
}
