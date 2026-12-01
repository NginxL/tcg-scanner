<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\RegistrationController;
use App\Controller\SecurityController;
use App\User\Entity\User;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[CoversClass(SecurityController::class)]
#[CoversClass(RegistrationController::class)]
final class SecurityTest extends WebTestCase
{
    private const string UNVERIFIED_EMAIL = 'security-unverified@example.com';

    private const string VERIFIED_EMAIL = 'security-verified@example.com';

    private const string PASSWORD = 'correct horse battery staple';

    private static ?string $dotenvDefault = null;

    #[\Override]
    protected function tearDown(): void
    {
        $this->setRegistrationEnabled(null);
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        foreach ([self::UNVERIFIED_EMAIL, self::VERIFIED_EMAIL, 'security-new@example.com'] as $email) {
            $user = $em->getRepository(User::class)->findOneBy([
                'email' => $email,
            ]);
            if ($user instanceof User) {
                $em->remove($user);
            }
        }
        $em->flush();
        self::ensureKernelShutdown();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedPathProvider(): iterable
    {
        yield 'browse index' => ['/browse'];
        yield 'browse sets' => ['/browse/game/1/sets'];
        yield 'browse cards' => ['/browse/set/1/cards'];
        yield 'collection' => ['/collection'];
        yield 'match page' => ['/match'];
        yield 'home' => ['/'];
    }

    #[DataProvider('protectedPathProvider')]
    public function testAnonymousUsersAreRedirectedToLogin(string $path): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, $path);

        self::assertResponseRedirects('/login');
    }

    public function testLoginPageIsPublic(): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();
    }

    public function testRegistrationIsDisabledByDefault(): void
    {
        // No override: assert against the tracked .env default
        $this->setRegistrationEnabled(null);
        self::assertSame('0', self::$dotenvDefault);
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/register');
        self::assertResponseStatusCodeSame(404);

        $crawler = $client->request(Request::METHOD_GET, '/login');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href="/register"]'), 'login page must not link to /register while disabled');
    }

    public function testRegistrationCanBeEnabled(): void
    {
        $this->setRegistrationEnabled('1');
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/register');
        self::assertResponseIsSuccessful();

        $crawler = $client->request(Request::METHOD_GET, '/login');
        self::assertCount(1, $crawler->filter('main a[href="/register"]'));
    }

    public function testRegistrationRejectsShortPasswords(): void
    {
        $this->setRegistrationEnabled('1');
        $client = self::createClient();
        $crawler = $client->request(Request::METHOD_GET, '/register');
        $form = $crawler->selectButton('Create account')->form();
        $form['registration_form[email]'] = 'security-new@example.com';
        $form['registration_form[plainPassword]'] = 'elevenchars';
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'at least 12 characters');
        self::assertNull($this->findUser('security-new@example.com'));
    }

    public function testRegistrationPostsAreRateLimited(): void
    {
        $this->setRegistrationEnabled('1');
        $client = self::createClient();
        // keep the in-memory limiter state between the requests
        $client->disableReboot();

        for ($i = 0; $i < 5; ++$i) {
            $client->request(Request::METHOD_POST, '/register', [
                'registration_form' => [
                    'email' => 'not-an-email',
                ],
            ]);
            self::assertResponseStatusCodeSame(422);
        }

        $client->request(Request::METHOD_POST, '/register', [
            'registration_form' => [
                'email' => 'not-an-email',
            ],
        ]);
        self::assertResponseStatusCodeSame(429);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidVerificationLinkProvider(): iterable
    {
        yield 'non-integer id' => ['/verify/email?id=abc'];
        yield 'unknown id' => ['/verify/email?id=2147483000'];
        yield 'missing id' => ['/verify/email'];
    }

    #[DataProvider('invalidVerificationLinkProvider')]
    public function testInvalidVerificationLinkRedirectsToLogin(string $url): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, $url);

        self::assertResponseRedirects('/login');
    }

    public function testInvalidSignatureShowsErrorFlashOnLoginPage(): void
    {
        $this->createUser(self::UNVERIFIED_EMAIL, false);
        $client = self::createClient();
        $id = $this->findUser(self::UNVERIFIED_EMAIL)?->getId();

        $client->request(Request::METHOD_GET, '/verify/email?id=' . (int) $id);
        self::assertResponseRedirects('/login');
        $client->followRedirect();

        self::assertSelectorExists('.toast .alert-error');
        self::assertFalse($this->findUser(self::UNVERIFIED_EMAIL)?->isVerified());
    }

    public function testUnverifiedUserCannotLogIn(): void
    {
        $this->createUser(self::UNVERIFIED_EMAIL, false);
        $client = self::createClient();

        $this->submitLogin($client, self::UNVERIFIED_EMAIL, self::PASSWORD);
        self::assertResponseRedirects('/login');
        $client->followRedirect();
        self::assertSelectorTextContains('.alert-error', 'confirm your email address');

        $client->request(Request::METHOD_GET, '/collection');
        self::assertResponseRedirects('/login');
    }

    public function testVerifiedUserCanLogIn(): void
    {
        $this->createUser(self::VERIFIED_EMAIL, true);
        $client = self::createClient();

        $this->submitLogin($client, self::VERIFIED_EMAIL, self::PASSWORD);
        self::assertResponseRedirects();

        $client->request(Request::METHOD_GET, '/collection');
        self::assertResponseIsSuccessful();
    }

    public function testLoginThrottlingIsEnabledOnMainFirewall(): void
    {
        // The test env raises max_attempts so repeated logins do not trip it; assert the limiter is wired.
        self::bootKernel();

        self::assertTrue(self::getContainer()->has('security.login_throttling.main.limiter'));
    }

    private function submitLogin(KernelBrowser $client, string $email, string $password): void
    {
        $crawler = $client->request(Request::METHOD_GET, '/login');
        $form = $crawler->selectButton('Log in')->form([
            '_username' => $email,
            '_password' => $password,
        ]);
        $client->submit($form);
    }

    private function createUser(string $email, bool $verified): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        \assert($hasher instanceof UserPasswordHasherInterface);

        $user = new User();
        $user->setEmail(new Email($email));
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
        $user->setIsVerified($verified);
        $em->persist($user);
        $em->flush();
        self::ensureKernelShutdown();
    }

    private function findUser(string $email): ?User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        return $em->getRepository(User::class)->findOneBy([
            'email' => $email,
        ]);
    }

    private function setRegistrationEnabled(?string $value): void
    {
        // Remember the value Dotenv loaded from the tracked .env (the real default) before any override
        $current = $_SERVER['REGISTRATION_ENABLED'] ?? '';
        self::$dotenvDefault ??= \is_string($current) ? $current : '';
        $effective = $value ?? self::$dotenvDefault;

        $_SERVER['REGISTRATION_ENABLED'] = $_ENV['REGISTRATION_ENABLED'] = $effective;
    }
}
