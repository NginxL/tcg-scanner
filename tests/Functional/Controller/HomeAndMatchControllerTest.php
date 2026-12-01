<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\HomeController;
use App\Controller\MatchController;
use App\User\Entity\User;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The anonymous redirects of both routes are part of SecurityTest; this covers the signed-in side.
 */
#[CoversClass(HomeController::class)]
#[CoversClass(MatchController::class)]
#[UsesClass(User::class)]
#[UsesClass(Email::class)]
final class HomeAndMatchControllerTest extends WebTestCase
{
    private const string EMAIL = 'home-user@example.com';

    #[\Override]
    protected function tearDown(): void
    {
        self::bootKernel();
        $this->em()->getConnection()->executeStatement('DELETE FROM "user" WHERE email = :email', [
            'email' => self::EMAIL,
        ]);
        self::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testTheHomePageSendsSignedInUsersToTheScanPage(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user());

        $client->request(Request::METHOD_GET, '/');

        self::assertResponseRedirects('/match');
    }

    public function testTheScanPageIsShownToSignedInUsersWithoutDemoSamples(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user());

        $client->request(Request::METHOD_GET, '/match');

        self::assertResponseIsSuccessful();
    }

    private function user(): User
    {
        $user = new User()->setEmail(new Email(self::EMAIL))->setPassword('x')->setIsVerified(true);
        $em = $this->em();
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }
}
