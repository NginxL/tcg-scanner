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
        foreach ([self::UNVERIFIED_EMAIL, self::VERIFIED_EMAIL, 'security-new@example.com', 'security-mixed@example.com'] as $email) {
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

    public function testLoginIgnoresTheCaseOfTheEmailAddress(): void
    {
        $this->createUser(self::VERIFIED_EMAIL, true);
        $client = self::createClient();

        $this->submitLogin($client, 'Security-Verified@Example.COM', self::PASSWORD);
        self::assertResponseRedirects();

        $client->request(Request::METHOD_GET, '/collection');
        self::assertResponseIsSuccessful();
    }

    public function testLogoutNeedsPostAndTheCsrfToken(): void
    {
        $this->createUser(self::VERIFIED_EMAIL, true);
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser($this->findUser(self::VERIFIED_EMAIL) ?? throw new \LogicException('user missing'));

        // A link, an image tag or a prefetch must not end the session.
        $client->request(Request::METHOD_GET, '/logout');
        self::assertResponseStatusCodeSame(405);
        $client->request(Request::METHOD_GET, '/collection');
        self::assertResponseIsSuccessful();

        // POST without a token: rejected, still logged in.
        $client->request(Request::METHOD_POST, '/logout', server: [
            'HTTP_ORIGIN' => 'http://localhost',
        ]);
        self::assertResponseStatusCodeSame(403);
        $client->request(Request::METHOD_GET, '/collection');
        self::assertResponseIsSuccessful();

        // POST with the token of the rendered form from the same origin logs out.
        $crawler = $client->request(Request::METHOD_GET, '/browse');
        $form = $crawler->filter('form[action="/logout"]')->first()->form();
        self::assertSame('post', strtolower($form->getMethod()));
        $client->submit($form, [], [
            'HTTP_ORIGIN' => 'http://localhost',
        ]);
        self::assertResponseRedirects();

        $client->request(Request::METHOD_GET, '/collection');
        self::assertResponseRedirects('/login');
    }

    public function testLogoutIsOfferedAsAFormOnTheNavbar(): void
    {
        $this->createUser(self::VERIFIED_EMAIL, true);
        $client = self::createClient();
        $client->loginUser($this->findUser(self::VERIFIED_EMAIL) ?? throw new \LogicException('user missing'));

        $crawler = $client->request(Request::METHOD_GET, '/browse');

        self::assertCount(1, $crawler->filter('form[action="/logout"][method="post"] input[name="_csrf_token"]'));
        self::assertCount(0, $crawler->filter('a[href="/logout"]'));
    }

    public function testRegistrationCreatesAnUnverifiedAccountAndSendsTheConfirmationMail(): void
    {
        $this->setRegistrationEnabled('1');
        $client = self::createClient();
        $client->enableProfiler();

        $this->submitRegistration($client, 'security-new@example.com');

        self::assertEmailCount(1);
        self::assertEmailHeaderSame(self::getMailerMessage() ?? throw new \LogicException('no mail'), 'subject', 'Please confirm your email');
        $flash = $this->followFlash($client);
        self::assertSame('Please confirm your email address using the link in the confirmation email before logging in.', $flash);
        self::assertFalse($this->findUser('security-new@example.com')?->isVerified());
    }

    public function testRegisteringAnExistingAddressLooksLikeANewRegistrationAndCreatesNothing(): void
    {
        $this->setRegistrationEnabled('1');
        $this->createUser(self::VERIFIED_EMAIL, true);
        $passwordHash = $this->findUser(self::VERIFIED_EMAIL)?->getPassword();

        $freshClient = $this->newClient();
        $this->submitRegistration($freshClient, 'security-new@example.com');
        $freshFlash = $this->followFlash($freshClient);

        $client = $this->newClient();
        $this->submitRegistration($client, self::VERIFIED_EMAIL);
        $flash = $this->followFlash($client);

        self::assertSame($freshFlash, $flash, 'a taken address must get the same visible answer as a new one');
        self::assertSame($passwordHash, $this->findUser(self::VERIFIED_EMAIL)?->getPassword(), 'the existing account must not be touched');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        self::assertSame(1, $em->getRepository(User::class)->count([
            'email' => self::VERIFIED_EMAIL,
        ]));
    }

    public function testRegisteringAnExistingAddressNotifiesTheOwnerInsteadOfFailing(): void
    {
        $this->setRegistrationEnabled('1');
        $this->createUser(self::VERIFIED_EMAIL, true);
        $client = self::createClient();
        $client->enableProfiler();

        $crawler = $client->request(Request::METHOD_GET, '/register');
        $client->submit($crawler->selectButton('Create account')->form([
            'registration_form[email]' => 'Security-Verified@Example.com',
            'registration_form[plainPassword]' => self::PASSWORD,
        ]));

        self::assertResponseRedirects('/login');
        self::assertEmailCount(1);
        $mail = self::getMailerMessage() ?? throw new \LogicException('no mail');
        self::assertEmailHeaderSame($mail, 'to', self::VERIFIED_EMAIL);
        self::assertEmailHeaderSame($mail, 'subject', 'Someone tried to register with your email address');
        self::assertEmailHtmlBodyContains($mail, '/verify/resend');
    }

    public function testResendVerificationMailsOnlyAnUnverifiedAccount(): void
    {
        $this->setRegistrationEnabled('1');
        $this->createUser(self::UNVERIFIED_EMAIL, false);
        $this->createUser(self::VERIFIED_EMAIL, true);

        $expectedAnswer = 'If an unconfirmed account exists for this address, we have sent a new confirmation email.';
        foreach ([
            self::UNVERIFIED_EMAIL => 1,
            self::VERIFIED_EMAIL => 0,
            'security-unknown@example.com' => 0,
        ] as $address => $expectedMails) {
            $client = $this->newClient();
            $client->enableProfiler();
            $answer = $this->resend($client, $address);
            self::assertEmailCount($expectedMails, message: $address);
            self::assertSame($expectedAnswer, $answer, 'the answer must not depend on the account: ' . $address);
        }
    }

    public function testResendMailContainsASignedConfirmationLink(): void
    {
        $this->setRegistrationEnabled('1');
        $this->createUser(self::UNVERIFIED_EMAIL, false);
        $client = self::createClient();
        $client->enableProfiler();

        $this->resend($client, 'SECURITY-unverified@example.com');

        self::assertEmailCount(1);
        $mail = self::getMailerMessage() ?? throw new \LogicException('no mail');
        self::assertEmailHeaderSame($mail, 'to', self::UNVERIFIED_EMAIL);
        self::assertEmailHtmlBodyContains($mail, '/verify/email?');
    }

    public function testResendIsRateLimitedPerClientIp(): void
    {
        $this->setRegistrationEnabled('1');
        $client = self::createClient();
        $client->disableReboot();

        for ($i = 0; $i < 5; ++$i) {
            $client->request(Request::METHOD_POST, '/verify/resend', [
                'resend_verification_form' => [
                    'email' => 'not-an-email',
                ],
            ]);
            self::assertResponseStatusCodeSame(422);
        }

        $client->request(Request::METHOD_POST, '/verify/resend', [
            'resend_verification_form' => [
                'email' => 'not-an-email',
            ],
        ]);
        self::assertResponseStatusCodeSame(429);
    }

    public function testResendIsNotAvailableWhileRegistrationIsDisabled(): void
    {
        $this->setRegistrationEnabled(null);
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/verify/resend');
        self::assertResponseStatusCodeSame(404);

        $crawler = $client->request(Request::METHOD_GET, '/login');
        self::assertCount(0, $crawler->filter('a[href="/verify/resend"]'));
    }

    /**
     * The token field must not start the browser-side double-submit cookie: the stateless manager would remember it for
     * the session and then refuse the logout form and the API calls of the scan page, which send no cookie.
     */
    public function testFormTokenFieldsDoNotUseTheDoubleSubmitCookie(): void
    {
        $this->setRegistrationEnabled('1');
        $client = self::createClient();

        foreach (['/register', '/verify/resend'] as $path) {
            $crawler = $client->request(Request::METHOD_GET, $path);
            $field = $crawler->filter('input[type="hidden"][name$="[_token]"]');
            self::assertCount(1, $field, $path);
            self::assertNull($field->attr('data-controller'), $path);
        }
    }

    public function testResendFormIsPublicAndLinkedFromTheLoginPage(): void
    {
        $this->setRegistrationEnabled('1');
        $client = self::createClient();

        $crawler = $client->request(Request::METHOD_GET, '/login');
        self::assertCount(1, $crawler->filter('main a[href="/verify/resend"]'));

        $client->request(Request::METHOD_GET, '/verify/resend');
        self::assertResponseIsSuccessful();
    }

    /**
     * Submits the registration form and asserts the redirect; the flash is read with followFlash() so the mails of this
     * request can still be inspected (the profiler keeps only the last request).
     */
    private function newClient(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return self::createClient();
    }

    private function submitRegistration(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request(Request::METHOD_GET, '/register');
        $client->submit($crawler->selectButton('Create account')->form([
            'registration_form[email]' => $email,
            'registration_form[plainPassword]' => self::PASSWORD,
        ]));
        self::assertResponseRedirects('/login');
    }

    private function followFlash(KernelBrowser $client): string
    {
        $client->followRedirect();

        return trim($client->getCrawler()->filter('.toast .alert-success span')->text());
    }

    private function resend(KernelBrowser $client, string $email): string
    {
        $crawler = $client->request(Request::METHOD_GET, '/verify/resend');
        $client->submit($crawler->selectButton('Send confirmation email')->form([
            'resend_verification_form[email]' => $email,
        ]));
        self::assertResponseRedirects('/login');
        $client->followRedirect();

        return trim($client->getCrawler()->filter('.toast .alert-success span')->text());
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
