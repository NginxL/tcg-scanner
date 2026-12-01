<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Shared\TcgCard\Entity\TcgCard as TcgCardEntity;
use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\User\Entity\User;
use App\User\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Symfony\Component\Panther\Client;
use Symfony\Component\Panther\PantherTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Browser test of the card browser (/browse): it only works when the Stimulus controllers of the app entry start.
 * A bundle in which Stimulus does not start (as in 0.2.0, where app.js stopped at an unresolved require.context) shows
 * the games, but clicking one does nothing.
 *
 * Requires the `selenium` Docker service to be running.
 */
final class CardBrowserTest extends PantherTestCase
{
    private const string EMAIL = 'e2e-browser@example.com';

    private const string PASSWORD = 'e2epassword';

    private static EntityManagerInterface $em;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::cleanUp();

        $user = new User();
        $user->setEmail(new Email(self::EMAIL));
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $user->setIsVerified(true);
        self::$em->persist($user);

        $card = new TcgCardEntity()
            ->setName('Sample Card A')
            ->setCardNumber(new CardNumber('E2E-BROWSE-001'))
            ->setRarity(new Rarity('R'))
            ->setImage('/favicon.svg');
        self::$em->persist($card);

        $game = new TcgGame()->setName('Sample Game')->setLanguage('en');
        $set = new TcgSet()->setName('Sample Set A')->setCode('SSA');
        $game->addSet($set);
        $set->addCard($card);
        self::$em->persist($game);
        self::$em->persist($set);
        self::$em->flush();
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::cleanUp();
        parent::tearDownAfterClass();
    }

    public function testGameShowsItsSetsAndASetShowsItsCards(): void
    {
        $client = $this->login();
        $client->request('GET', '/browse');

        // Nothing is loaded yet
        self::assertSelectorExists('[data-action="click->browse#loadSets"]');
        self::assertSelectorTextNotContains('#browse-panel', 'Sample Set A');

        $client->getWebDriver()->findElement(WebDriverBy::cssSelector('[data-action="click->browse#loadSets"]'))->click();
        $client->waitForElementToContain('#browse-panel', 'Sample Set A', 10);

        $client->getWebDriver()->findElement(WebDriverBy::cssSelector('#browse-panel [data-action="click->browse#loadCards"]'))->click();
        $client->waitForElementToContain('#browse-panel', 'Sample Card A', 10);
        self::assertSelectorTextContains('#browse-panel', '#E2E-BROWSE-001');

        // The breadcrumb follows the clicks (it is updated by the controller)
        self::assertSelectorTextContains('.breadcrumbs', 'Sample Game');
        self::assertSelectorTextContains('.breadcrumbs', 'Sample Set A');
    }

    private static function cleanUp(): void
    {
        // The browser test boots its own kernel per test: always work with a fresh entity manager
        self::ensureKernelShutdown();
        self::bootKernel();
        self::$em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([[TcgSet::class, 'Sample Set A'], [TcgGame::class, 'Sample Game'], [TcgCardEntity::class, 'Sample Card A']] as [$class, $name]) {
            foreach (self::$em->getRepository($class)->findBy([
                'name' => $name,
            ]) as $entity) {
                self::$em->remove($entity);
            }
            self::$em->flush();
        }
        foreach (self::$em->getRepository(User::class)->findBy([
            'email' => self::EMAIL,
        ]) as $user) {
            self::$em->remove($user);
        }
        self::$em->flush();
    }

    private function login(): Client
    {
        $capabilities = DesiredCapabilities::chrome();
        $capabilities->setCapability('acceptInsecureCerts', true);

        $client = self::createPantherClient(
            [
                'browser' => PantherTestCase::SELENIUM,
            ],
            [],
            [
                'host' => $_SERVER['PANTHER_WEBDRIVER_URL'] ?? 'http://selenium:4444',
                'capabilities' => $capabilities,
            ],
        );

        $crawler = $client->request('GET', '/login');
        $form = $crawler->selectButton('Log in')->form();
        $form['_username'] = self::EMAIL;
        $form['_password'] = self::PASSWORD;
        $client->submit($form);
        $client->getWebDriver()->wait(5)->until(
            static fn (RemoteWebDriver $driver): bool => ! str_contains($driver->getCurrentURL(), '/login')
        );

        return $client;
    }
}
