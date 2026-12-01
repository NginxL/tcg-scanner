<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\TcgCard;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use App\Shared\TcgCard\Repository\TcgCardRepository;
use App\Shared\TcgCard\Repository\TcgGameRepository;
use App\Shared\TcgCard\Repository\TcgSetRepository;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\FindId;
use App\Shared\TcgCard\ValueObject\Rarity;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(TcgGameRepository::class)]
#[CoversClass(TcgSetRepository::class)]
#[CoversClass(TcgCardRepository::class)]
#[UsesClass(TcgGame::class)]
#[UsesClass(TcgSet::class)]
#[UsesClass(TcgCard::class)]
#[UsesClass(CardNumber::class)]
#[UsesClass(Rarity::class)]
#[UsesClass(FindId::class)]
final class CardRepositoriesTest extends KernelTestCase
{
    private const string GAME = 'Repository Test Game';

    private EntityManagerInterface $em;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $this->em = $em;
        $this->cleanUp();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testCreateOrGetGameCreatesOnceAndReturnsTheStoredGameAfterwards(): void
    {
        $games = $this->gameRepository();

        $created = $games->createOrGet(self::GAME, 'en', '/demo/images/logo.png');
        $this->em->flush();
        $again = $games->createOrGet(self::GAME, 'en', 'ignored.png');

        self::assertSame($created, $again);
        self::assertNotNull($created->getId());
        self::assertSame('/demo/images/logo.png', $again->getLogo(), 'an existing game keeps its logo');
        self::assertSame(1, $games->count([
            'name' => self::GAME,
        ]));
    }

    public function testTheSameGameInAnotherLanguageIsAnotherGame(): void
    {
        $games = $this->gameRepository();

        $english = $games->createOrGet(self::GAME, 'en', '');
        $japanese = $games->createOrGet(self::GAME, 'jp', '');
        $this->em->flush();

        self::assertNotSame($english, $japanese);
        self::assertSame('en', $english->getLanguage());
        self::assertSame('jp', $japanese->getLanguage());
        self::assertSame(2, $games->count([
            'name' => self::GAME,
        ]));
    }

    public function testCreateOrGetSetReusesTheSetWithTheSameNameAndCode(): void
    {
        $game = $this->gameRepository()->createOrGet(self::GAME, 'en', '');
        $sets = $this->setRepository();

        $first = $sets->createOrGet($game, 'Sample Set One', 'TS1');
        $this->em->flush();

        self::assertSame($first, $sets->createOrGet($game, 'Sample Set One', 'TS1'));
        self::assertNotSame($first, $sets->createOrGet($game, 'Sample Set One', 'TS2'));
        self::assertNotSame($first, $sets->createOrGet($game, 'Sample Set Two', 'TS1'));
        self::assertSame($game, $first->getTcgGame());
        self::assertSame('TS1', $first->getCode());
        self::assertSame('Sample Set One', $first->getName());
    }

    public function testCreateOrGetSetKeepsTheSameNameAndCodeOfAnotherGameApart(): void
    {
        $games = $this->gameRepository();
        $english = $games->createOrGet(self::GAME, 'en', '');
        $japanese = $games->createOrGet(self::GAME, 'jp', '');
        $sets = $this->setRepository();

        $englishSet = $sets->createOrGet($english, 'Sample Set One', 'TS1');
        $this->em->flush();
        $japaneseSet = $sets->createOrGet($japanese, 'Sample Set One', 'TS1');
        $this->em->flush();

        self::assertNotSame($englishSet, $japaneseSet);
        self::assertSame($english, $englishSet->getTcgGame());
        self::assertSame($japanese, $japaneseSet->getTcgGame());
        self::assertSame($japaneseSet, $sets->createOrGet($japanese, 'Sample Set One', 'TS1'));
        self::assertSame(2, $sets->count([
            'code' => 'TS1',
        ]));
    }

    public function testCardsAreStoredWithTheirValueObjectsAndFoundByThem(): void
    {
        $cards = $this->cardRepository();

        $cards->create($this->card('Sample Card A', 'TS1/001', 'C'));
        $this->em->flush();
        $this->em->clear();

        $found = $cards->findOneBy([
            'cardNumber' => 'TS1/001',
            'rarity' => 'C',
        ]);
        self::assertInstanceOf(TcgCard::class, $found);
        self::assertSame('Sample Card A', $found->getName());
        self::assertSame('TS1/001', $found->getCardNumber()?->value());
        self::assertSame('C', $found->getRarity()?->value());
        self::assertSame('TS1/001 C', $found->getFindId()?->value());
        self::assertNull($cards->findOneBy([
            'cardNumber' => 'TS1/001',
            'rarity' => 'RR',
        ]));
    }

    public function testTheSameCardNumberWithAnotherRarityIsAnotherCard(): void
    {
        $cards = $this->cardRepository();

        $cards->create($this->card('Sample Card A', 'TS1/001', 'C'));
        $cards->create($this->card('Sample Card A', 'TS1/001', 'RR'));
        $this->em->flush();

        self::assertSame(2, $cards->count([
            'cardNumber' => 'TS1/001',
        ]));
    }

    private function card(string $name, string $number, string $rarity): TcgCard
    {
        return new TcgCard()
            ->setName($name)
            ->setCardNumber(new CardNumber($number))
            ->setRarity(new Rarity($rarity))
            ->setImage('/demo/images/sample.png');
    }

    private function gameRepository(): TcgGameRepository
    {
        $repository = $this->em->getRepository(TcgGame::class);
        \assert($repository instanceof TcgGameRepository);

        return $repository;
    }

    private function setRepository(): TcgSetRepository
    {
        $repository = $this->em->getRepository(TcgSet::class);
        \assert($repository instanceof TcgSetRepository);

        return $repository;
    }

    private function cardRepository(): TcgCardRepository
    {
        $repository = $this->em->getRepository(TcgCard::class);
        \assert($repository instanceof TcgCardRepository);

        return $repository;
    }

    private function cleanUp(): void
    {
        $this->em->clear();
        $connection = $this->em->getConnection();
        $connection->executeStatement('DELETE FROM tcg_set WHERE code IN (\'TS1\', \'TS2\')');
        $connection->executeStatement('DELETE FROM tcg_game WHERE name = :name', [
            'name' => self::GAME,
        ]);
        $connection->executeStatement('DELETE FROM tcg_card WHERE card_number = \'TS1/001\'');
    }
}
