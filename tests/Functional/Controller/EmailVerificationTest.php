<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\RegistrationController;
use App\User\Entity\User;
use App\User\Security\EmailVerifier;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email as MimeEmail;

/**
 * The whole sign-up path: register, receive the signed link by mail, follow it (or a damaged copy of it).
 */
#[CoversClass(RegistrationController::class)]
#[CoversClass(EmailVerifier::class)]
#[UsesClass(User::class)]
#[UsesClass(Email::class)]
final class EmailVerificationTest extends WebTestCase
{
    private const string FIRST = 'verify-first@example.com';

    private const string SECOND = 'verify-second@example.com';

    private const string PASSWORD = 'correct horse battery staple';

    #[\Override]
    protected function setUp(): void
    {
        $_SERVER['REGISTRATION_ENABLED'] = $_ENV['REGISTRATION_ENABLED'] = '1';
        $this->deleteUsers();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteUsers();
        $_SERVER['REGISTRATION_ENABLED'] = $_ENV['REGISTRATION_ENABLED'] = '0';
        parent::tearDown();
    }

    public function testTheLinkFromTheConfirmationMailVerifiesTheAccount(): void
    {
        $client = $this->registerAndGetClient(self::FIRST);
        $link = $this->signedLinkFromTheMail();

        self::assertFalse($this->user(self::FIRST)->isVerified());

        $client->request(Request::METHOD_GET, $link);
        self::assertResponseRedirects('/login');
        $client->followRedirect();

        // the flash of the registration is still queued in the session, so look at all success messages
        self::assertStringContainsString('Your email address has been verified.', implode(' | ', $client->getCrawler()->filter('.toast .alert-success')->each(static fn (Crawler $node): string => $node->text())));
        self::assertTrue($this->user(self::FIRST)->isVerified());
    }

    public function testAVerifiedAccountCanLogInAfterwards(): void
    {
        $client = $this->registerAndGetClient(self::FIRST);
        $link = $this->signedLinkFromTheMail();
        $client->request(Request::METHOD_GET, $link);

        $crawler = $client->request(Request::METHOD_GET, '/login');
        $client->submit($crawler->selectButton('Log in')->form([
            '_username' => self::FIRST,
            '_password' => self::PASSWORD,
        ]));
        self::assertResponseRedirects();

        $client->request(Request::METHOD_GET, '/collection');
        self::assertResponseIsSuccessful();
    }

    public function testTheLinkCanBeFollowedAgain(): void
    {
        $client = $this->registerAndGetClient(self::FIRST);
        $link = $this->signedLinkFromTheMail();

        $client->request(Request::METHOD_GET, $link);
        $client->request(Request::METHOD_GET, $link);
        self::assertResponseRedirects('/login');
        $client->followRedirect();

        self::assertSelectorExists('.toast .alert-success');
        self::assertTrue($this->user(self::FIRST)->isVerified());
    }

    public function testATamperedSignatureDoesNotVerify(): void
    {
        $client = $this->registerAndGetClient(self::FIRST);
        $link = $this->signedLinkFromTheMail();
        $tampered = preg_replace('/signature=[^&]+/', 'signature=' . str_repeat('A', 43), $link);
        self::assertIsString($tampered);
        self::assertNotSame($link, $tampered);

        $client->request(Request::METHOD_GET, $tampered);
        self::assertResponseRedirects('/login');
        $client->followRedirect();

        self::assertSelectorExists('.toast .alert-error');
        self::assertFalse($this->user(self::FIRST)->isVerified());
    }

    public function testALinkWithoutItsSignatureDoesNotVerify(): void
    {
        $client = $this->registerAndGetClient(self::FIRST);
        $id = $this->user(self::FIRST)->getId();

        $client->request(Request::METHOD_GET, '/verify/email?id=' . (int) $id);
        self::assertResponseRedirects('/login');
        $client->followRedirect();

        self::assertSelectorExists('.toast .alert-error');
        self::assertFalse($this->user(self::FIRST)->isVerified());
    }

    public function testAnExpiredLinkDoesNotVerify(): void
    {
        $client = $this->registerAndGetClient(self::FIRST);
        $link = $this->signedLinkFromTheMail();
        $expired = preg_replace('/expires=\d+/', 'expires=' . (time() - 60), $link);
        self::assertIsString($expired);
        self::assertNotSame($link, $expired);

        $client->request(Request::METHOD_GET, $expired);
        self::assertResponseRedirects('/login');

        self::assertFalse($this->user(self::FIRST)->isVerified());
    }

    public function testALinkIsBoundToItsAccount(): void
    {
        $client = $this->registerAndGetClient(self::FIRST);
        $linkOfFirst = $this->signedLinkFromTheMail();
        $this->registerAnother($client, self::SECOND);
        $secondId = $this->user(self::SECOND)->getId();
        $linkForSecond = preg_replace('/id=\d+/', 'id=' . (int) $secondId, $linkOfFirst);
        self::assertIsString($linkForSecond);

        $client->request(Request::METHOD_GET, $linkForSecond);
        self::assertResponseRedirects('/login');

        self::assertFalse($this->user(self::SECOND)->isVerified());
        self::assertFalse($this->user(self::FIRST)->isVerified());
    }

    private function registerAndGetClient(string $email): KernelBrowser
    {
        $client = self::createClient();
        $client->enableProfiler();
        $this->submitRegistration($client, $email);

        return $client;
    }

    private function registerAnother(KernelBrowser $client, string $email): void
    {
        $client->enableProfiler();
        $this->submitRegistration($client, $email);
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

    private function signedLinkFromTheMail(): string
    {
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $mail);
        self::assertSame(1, preg_match('/href="([^"]*\/verify\/email\?[^"]+)"/', (string) $mail->getHtmlBody(), $matches));

        return html_entity_decode($matches[1]);
    }

    private function user(string $email): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->clear();
        $user = $em->getRepository(User::class)->findOneBy([
            'email' => $email,
        ]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function deleteUsers(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->getConnection()->executeStatement('DELETE FROM "user" WHERE email IN (:a, :b)', [
            'a' => self::FIRST,
            'b' => self::SECOND,
        ]);
        self::ensureKernelShutdown();
    }
}
