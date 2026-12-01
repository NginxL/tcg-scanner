<?php

declare(strict_types=1);

namespace App\Tests\Functional\Locale;

use App\Controller\RegistrationController;
use App\Controller\SecurityController;
use App\User\Entity\User;
use App\User\Validator\StrongPassword;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email as MimeEmail;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Login, registration and resend in both languages: forms that are labelled for assistive technology, validation
 * messages of the project's own password rule, the flash messages and the language of the e-mails.
 */
#[CoversClass(SecurityController::class)]
#[CoversClass(RegistrationController::class)]
#[CoversClass(StrongPassword::class)]
final class LocalizedAuthenticationTest extends WebTestCase
{
    private const string GERMAN = 'de-DE,de;q=0.9';

    private const string PASSWORD = 'correct horse battery staple';

    private const string EMAIL = 'i18n-auth@example.com';

    private static ?string $dotenvDefault = null;

    #[\Override]
    protected function setUp(): void
    {
        $current = $_SERVER['REGISTRATION_ENABLED'] ?? '';
        self::$dotenvDefault ??= \is_string($current) ? $current : '';
        $_SERVER['REGISTRATION_ENABLED'] = $_ENV['REGISTRATION_ENABLED'] = '1';
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_SERVER['REGISTRATION_ENABLED'] = $_ENV['REGISTRATION_ENABLED'] = self::$dotenvDefault ?? '';
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->em()->getConnection()->executeStatement('DELETE FROM "user" WHERE email LIKE \'i18n-auth%\'');
        self::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testTheRegistrationFormIsLabelledAndStatesThePasswordRulesBeforeTheUserFails(): void
    {
        $client = $this->client('en');

        $crawler = $client->request(Request::METHOD_GET, '/register');

        $email = $crawler->filter('input#registration_form_email');
        self::assertCount(1, $email);
        self::assertSame('Email', trim($crawler->filter('label[for=registration_form_email]')->text()));
        self::assertNotNull($email->attr('required'));
        $password = $crawler->filter('input#registration_form_plainPassword');
        self::assertSame('Password', trim($crawler->filter('label[for=registration_form_plainPassword]')->text()));
        self::assertNotNull($password->attr('required'));
        self::assertSame('new-password', $password->attr('autocomplete'));
        self::assertSame('registration_form_plainPassword_hint', $password->attr('aria-describedby'));
        self::assertSame(
            'At least 12 characters. A password that has appeared in a data breach is not accepted.',
            trim($crawler->filter('#registration_form_plainPassword_hint')->text()),
        );
        self::assertNull($password->attr('aria-invalid'), 'nothing is wrong before the user has typed');
        self::assertCount(0, $crawler->filter('[role=alert]'));
    }

    public function testErrorsAreConnectedToTheirFieldAndAnnounced(): void
    {
        $client = $this->client('en');

        $crawler = $client->request(Request::METHOD_GET, '/register');

        $crawler = $client->submit($crawler->selectButton('Create account')->form([
            'registration_form[email]' => 'not-an-address',
            'registration_form[plainPassword]' => 'short',
        ]));

        $password = $crawler->filter('input#registration_form_plainPassword');
        self::assertSame('true', $password->attr('aria-invalid'));
        self::assertSame('registration_form_plainPassword_hint registration_form_plainPassword_errors', $password->attr('aria-describedby'));
        self::assertSame(
            'The password must be at least 12 characters long.',
            trim($crawler->filter('#registration_form_plainPassword_errors')->text()),
        );
        $email = $crawler->filter('input#registration_form_email');
        self::assertSame('true', $email->attr('aria-invalid'));
        self::assertSame('registration_form_email_errors', $email->attr('aria-describedby'));
        self::assertCount(1, $crawler->filter('#registration_form_email_errors'));
    }

    public function testTheValidationMessagesOfTheProjectAreGerman(): void
    {
        $client = $this->client(self::GERMAN);

        $crawler = $client->request(Request::METHOD_GET, '/register');

        self::assertSame('Passwort', trim($crawler->filter('label[for=registration_form_plainPassword]')->text()));
        self::assertSame(
            'Mindestens 12 Zeichen. Ein Passwort, das in einem Datenleck aufgetaucht ist, wird nicht akzeptiert.',
            trim($crawler->filter('#registration_form_plainPassword_hint')->text()),
        );

        $crawler = $client->submit($crawler->selectButton('Konto erstellen')->form([
            'registration_form[email]' => 'i18n-auth-short@example.com',
            'registration_form[plainPassword]' => 'kurz',
        ]));

        self::assertSame(
            'Das Passwort muss mindestens 12 Zeichen lang sein.',
            trim($crawler->filter('#registration_form_plainPassword_errors')->text()),
        );
    }

    public function testAnEmptyPasswordIsAskedForInGerman(): void
    {
        $client = $this->client(self::GERMAN);

        $crawler = $client->request(Request::METHOD_GET, '/register');

        $crawler = $client->submit($crawler->selectButton('Konto erstellen')->form([
            'registration_form[email]' => 'i18n-auth-empty@example.com',
            'registration_form[plainPassword]' => '',
        ]));

        self::assertSame('Bitte gib ein Passwort ein.', trim($crawler->filter('#registration_form_plainPassword_errors')->text()));
    }

    public function testTheConfirmationMailAndTheFlashMessageAreInTheLanguageOfTheRequest(): void
    {
        $client = $this->client(self::GERMAN);
        $client->enableProfiler();
        $crawler = $client->request(Request::METHOD_GET, '/register');
        $client->submit($crawler->selectButton('Konto erstellen')->form([
            'registration_form[email]' => self::EMAIL,
            'registration_form[plainPassword]' => self::PASSWORD,
        ]));

        self::assertResponseRedirects('/login');
        self::assertEmailCount(1);
        $mail = self::getMailerMessage() ?? throw new \LogicException('no mail');
        self::assertEmailHeaderSame($mail, 'subject', 'Bitte bestätige deine E-Mail-Adresse');
        self::assertInstanceOf(MimeEmail::class, $mail);
        $html = (string) $mail->getHtmlBody();
        self::assertStringContainsString('<html lang="de">', $html);
        self::assertStringContainsString('Willkommen bei TCG Scanner!', $html);
        self::assertStringContainsString('Dieser Link ist 24 Stunden gültig.', $html);
        self::assertStringNotContainsString('Welcome to', $html);
        self::assertStringContainsString('/verify/email', $html);

        $client->followRedirect();
        self::assertSame(
            'Bitte bestätige deine E-Mail-Adresse über den Link in der Bestätigungs-E-Mail, bevor du dich anmeldest.',
            trim($client->getCrawler()->filter('.toast .alert-success span')->text()),
        );
    }

    public function testTheConfirmationMailIsEnglishForAnEnglishRequest(): void
    {
        $client = $this->client('en-GB,en;q=0.9');
        $client->enableProfiler();
        $crawler = $client->request(Request::METHOD_GET, '/register');
        $client->submit($crawler->selectButton('Create account')->form([
            'registration_form[email]' => self::EMAIL,
            'registration_form[plainPassword]' => self::PASSWORD,
        ]));

        $mail = self::getMailerMessage() ?? throw new \LogicException('no mail');
        self::assertEmailHeaderSame($mail, 'subject', 'Please confirm your email');
        self::assertInstanceOf(MimeEmail::class, $mail);
        $html = (string) $mail->getHtmlBody();
        self::assertStringContainsString('<html lang="en">', $html);
        self::assertStringContainsString('Welcome to TCG Scanner!', $html);
        self::assertStringContainsString('This link is valid for 24 hours.', $html);
    }

    public function testTheNoticeToAnExistingAccountIsGermanToo(): void
    {
        $this->createUser(self::EMAIL, true);
        $client = $this->client(self::GERMAN);
        $client->enableProfiler();
        $crawler = $client->request(Request::METHOD_GET, '/register');
        $client->submit($crawler->selectButton('Konto erstellen')->form([
            'registration_form[email]' => self::EMAIL,
            'registration_form[plainPassword]' => self::PASSWORD,
        ]));

        $mail = self::getMailerMessage() ?? throw new \LogicException('no mail');
        self::assertEmailHeaderSame($mail, 'subject', 'Jemand hat versucht, sich mit deiner E-Mail-Adresse zu registrieren');
        self::assertInstanceOf(MimeEmail::class, $mail);
        $html = (string) $mail->getHtmlBody();
        self::assertStringContainsString('<html lang="de">', $html);
        self::assertStringContainsString('Wenn du das warst, <a href="http://localhost/login" style="color: #818cf8;">melde dich an</a>.', $html);
        self::assertStringContainsString('/verify/resend', $html);
    }

    public function testTheResendFormAndItsAnswerAreGerman(): void
    {
        $client = $this->client(self::GERMAN);

        $crawler = $client->request(Request::METHOD_GET, '/verify/resend');

        self::assertSame('E-Mail', trim($crawler->filter('label[for=resend_verification_form_email]')->text()));
        self::assertNotNull($crawler->filter('input#resend_verification_form_email')->attr('required'));
        $client->submit($crawler->selectButton('Bestätigungs-E-Mail senden')->form([
            'resend_verification_form[email]' => self::EMAIL,
        ]));
        self::assertResponseRedirects('/login');
        $client->followRedirect();

        self::assertSame(
            'Gibt es zu dieser Adresse ein unbestätigtes Konto, haben wir eine neue Bestätigungs-E-Mail geschickt.',
            trim($client->getCrawler()->filter('.toast .alert-success span')->text()),
        );
    }

    public function testTheLoginErrorIsGermanAndConnectedToTheFields(): void
    {
        $this->createUser(self::EMAIL, false);
        $client = $this->client(self::GERMAN);

        $crawler = $client->request(Request::METHOD_GET, '/login');
        $client->submit($crawler->selectButton('Anmelden')->form([
            '_username' => self::EMAIL,
            '_password' => self::PASSWORD,
        ]));
        self::assertResponseRedirects('/login');
        $crawler = $client->followRedirect();

        $alert = $crawler->filter('#login-error');
        self::assertSame('alert', $alert->attr('role'));
        self::assertSame('Bitte bestätige zuerst deine E-Mail-Adresse über den Link in der Bestätigungs-E-Mail.', trim($alert->text()));
        self::assertSame('login-error', $crawler->filter('input#password')->attr('aria-describedby'));
        self::assertSame('true', $crawler->filter('input#username')->attr('aria-invalid'));
    }

    public function testWrongCredentialsAreReportedInGermanBySymfony(): void
    {
        $client = $this->client(self::GERMAN);

        $crawler = $client->request(Request::METHOD_GET, '/login');
        $client->submit($crawler->selectButton('Anmelden')->form([
            '_username' => 'i18n-auth-nobody@example.com',
            '_password' => 'whatever whatever',
        ]));
        $crawler = $client->followRedirect();

        self::assertSame('Fehlerhafte Zugangsdaten.', trim($crawler->filter('#login-error')->text()));
    }

    public function testTheLoginFormLabelsAreConnectedAndEnglishByDefault(): void
    {
        $client = self::createClient();

        $crawler = $client->request(Request::METHOD_GET, '/login');

        self::assertSame('Email', trim($crawler->filter('label[for=username]')->text()));
        self::assertSame('Password', trim($crawler->filter('label[for=password]')->text()));
        self::assertNotNull($crawler->filter('input#username')->attr('required'));
        self::assertNotNull($crawler->filter('input#password')->attr('required'));
        self::assertNull($crawler->filter('input#username')->attr('aria-invalid'));
        self::assertCount(0, $crawler->filter('#login-error'));
    }

    /**
     * A browser sends its language with every request, also when it follows a redirect.
     */
    private function client(string $acceptLanguage): KernelBrowser
    {
        $client = self::createClient();
        $client->setServerParameter('HTTP_ACCEPT_LANGUAGE', $acceptLanguage);

        return $client;
    }

    private function createUser(string $email, bool $verified): void
    {
        self::bootKernel();
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        \assert($hasher instanceof UserPasswordHasherInterface);
        $user = new User();
        $user->setEmail(new Email($email));
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
        $user->setIsVerified($verified);
        $this->em()->persist($user);
        $this->em()->flush();
        self::ensureKernelShutdown();
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }
}
