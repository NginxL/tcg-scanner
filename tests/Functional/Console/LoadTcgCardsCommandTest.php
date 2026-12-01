<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Import\TcgCard\Console\LoadTcgCardsCommand;
use App\Import\TcgCard\Loader\TcgCardWeissSchwarzLoader;
use App\Import\TcgCard\Reader\JsonFileReader;
use App\Import\TcgCard\Service\TcgCardImportService;
use App\Shared\TcgCard\Document\TcgCard as TcgCardDocument;
use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use Doctrine\DBAL\Connection;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Imports small invented JSON files through the real services into PostgreSQL and MongoDB.
 *
 * The import writes into the same tables and collection the other tests use, so every row of this test carries
 * the language "xx" (games) or the set code "TS1" and is removed before and after each test.
 */
#[CoversClass(LoadTcgCardsCommand::class)]
#[CoversClass(TcgCardImportService::class)]
#[CoversClass(TcgCardWeissSchwarzLoader::class)]
#[UsesClass(JsonFileReader::class)]
final class LoadTcgCardsCommandTest extends KernelTestCase
{
    private const string LANGUAGE = 'xx';

    private string $directory;

    /**
     * The import (re)creates the vector search index of the card collection. Wait until it is queryable and never drop
     * the collection here: other tests drop and rebuild it and the search engine of the local MongoDB gets stuck on an
     * index that is dropped while it is still being built.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::bootKernel();
        $dm = self::getContainer()->get(DocumentManager::class);
        \assert($dm instanceof DocumentManager);
        $schemaManager = $dm->getSchemaManager();
        $schemaManager->ensureIndexes();
        $schemaManager->createSearchIndexes();
        $schemaManager->waitForSearchIndexes([TcgCardDocument::class], 30_000);
        self::ensureKernelShutdown();
    }

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->directory = sys_get_temp_dir() . '/import-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->cleanUp();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanUp();
        foreach ($this->files($this->directory) as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    public function testImportsAJsonFileIntoGameSetCardsAndSearchDocuments(): void
    {
        $this->writeCards('set-one.json', [
            $this->row('Sample Card A', 'TS1/001', 'C'),
            $this->row('Sample Card B', 'TS1/002', 'RR'),
        ]);

        $tester = $this->tester();
        self::assertSame(Command::SUCCESS, $this->import($tester));

        self::assertStringContainsString('Successfully loaded 2 tcg cards from set-one.json.', $tester->getDisplay());

        $game = $this->em()->getRepository(TcgGame::class)->findOneBy([
            'language' => self::LANGUAGE,
        ]);
        self::assertInstanceOf(TcgGame::class, $game);
        self::assertSame('Weiss Schwarz', $game->getName());

        $set = $this->em()->getRepository(TcgSet::class)->findOneBy([
            'code' => 'TS1',
        ]);
        self::assertInstanceOf(TcgSet::class, $set);
        self::assertSame('Sample Set One', $set->getName());
        self::assertSame($game->getId(), $set->getTcgGame()->getId());
        self::assertSame('/demo/images/sample-a.png', $set->getPreviewImage(), 'the first card gives the set its preview');
        self::assertSame(
            ['TS1/001 C', 'TS1/002 RR'],
            $set->getCards()->map(static fn (TcgCard $card): string => (string) $card->getFindId())->toArray(),
        );

        $card = $this->em()->getRepository(TcgCard::class)->findOneBy([
            'cardNumber' => 'TS1/002',
        ]);
        self::assertInstanceOf(TcgCard::class, $card);
        self::assertSame('Sample Card B', $card->getName());
        self::assertSame('RR', $card->getRarity()?->value());
        self::assertSame('/demo/images/sample-b.png', $card->getImage());
        self::assertSame('Sample Card B', $card->getSourceData()['name'] ?? null);

        $document = $this->findDocument('TS1/002 RR');
        self::assertInstanceOf(TcgCardDocument::class, $document);
        self::assertSame('Sample Card B. TS1/002. RR', $document->summary);
        self::assertSame(['/demo/images/sample-b.png'], $document->imageUrls);
        self::assertSame(0, $this->dm()->getDocumentCollection(TcgCardDocument::class)->countDocuments([
            'findId' => 'TS1/002 RR',
            'embeddingVector' => [
                '$exists' => true,
            ],
        ]), 'vectors are created by the vectorize command, not by the import');
    }

    public function testImportingTheSameFileAgainChangesNothing(): void
    {
        $this->writeCards('set-one.json', [
            $this->row('Sample Card A', 'TS1/001', 'C'),
            $this->row('Sample Card B', 'TS1/002', 'RR'),
        ]);
        $this->import($this->tester());
        $before = $this->counts();

        $tester = $this->tester();
        self::assertSame(Command::SUCCESS, $this->import($tester));

        self::assertSame($before, $this->counts());
        self::assertSame([
            'games' => 1,
            'sets' => 1,
            'cards' => 2,
            'set cards' => 2,
            'documents' => 2,
        ], $before);
        self::assertStringContainsString('Successfully loaded 2 tcg cards', $tester->getDisplay());
    }

    public function testANewFileAddsToTheExistingSetWithoutDuplicates(): void
    {
        $this->writeCards('a-first.json', [$this->row('Sample Card A', 'TS1/001', 'C')]);
        $this->import($this->tester());
        unlink($this->directory . '/a-first.json');

        $this->writeCards('b-second.json', [
            $this->row('Sample Card A', 'TS1/001', 'C'),
            $this->row('Sample Card C', 'TS1/003', 'U'),
        ]);
        self::assertSame(Command::SUCCESS, $this->import($this->tester()));

        self::assertSame([
            'games' => 1,
            'sets' => 1,
            'cards' => 2,
            'set cards' => 2,
            'documents' => 2,
        ], $this->counts());
    }

    public function testRowsWithoutARarityAreSkippedAndNotCounted(): void
    {
        $this->writeCards('set-one.json', [
            $this->row('Sample Card A', 'TS1/001', 'C'),
            [
                'name' => 'Sample Card Without Rarity',
                'code' => 'TS1/009',
                'expansion' => 'Sample Set One',
                'set' => 'TS1',
            ],
            [
                'name' => 'Sample Card Numeric Rarity',
                'code' => 'TS1/010',
                'rarity' => 5,
                'expansion' => 'Sample Set One',
                'set' => 'TS1',
            ],
        ]);

        $tester = $this->tester();
        self::assertSame(Command::SUCCESS, $this->import($tester));

        self::assertStringContainsString('Successfully loaded 1 tcg cards', $tester->getDisplay());
        self::assertSame(1, $this->counts()['cards']);
    }

    public function testFilesOtherThanJsonAreIgnoredAndSubdirectoriesAreRead(): void
    {
        file_put_contents($this->directory . '/notes.txt', 'not an import file');
        mkdir($this->directory . '/nested');
        file_put_contents($this->directory . '/nested/set-two.json', json_encode([$this->row('Sample Card A', 'TS1/001', 'C')], \JSON_THROW_ON_ERROR));

        $tester = $this->tester();
        self::assertSame(Command::SUCCESS, $this->import($tester));

        self::assertStringContainsString('set-two.json', $tester->getDisplay());
        self::assertStringNotContainsString('notes.txt', $tester->getDisplay());
        self::assertSame(1, $this->counts()['cards']);

        unlink($this->directory . '/notes.txt');
        unlink($this->directory . '/nested/set-two.json');
        rmdir($this->directory . '/nested');
    }

    public function testABrokenFileFailsTheCommandAndLeavesEarlierDataIntact(): void
    {
        $this->writeCards('set-one.json', [
            $this->row('Sample Card A', 'TS1/001', 'C'),
            $this->row('Sample Card B', 'TS1/002', 'RR'),
        ]);
        $this->import($this->tester());
        $before = $this->counts();
        unlink($this->directory . '/set-one.json');

        file_put_contents($this->directory . '/broken.json', '{"name": "Sample Card A", ');
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $this->import($tester));
        self::assertStringContainsString('Failed to load tcg cards: Failed to load data from source:', $tester->getDisplay());
        self::assertStringContainsString('broken.json', $tester->getDisplay());
        self::assertSame($before, $this->counts());
        self::assertInstanceOf(TcgCard::class, $this->em()->getRepository(TcgCard::class)->findOneBy([
            'cardNumber' => 'TS1/001',
        ]));
    }

    public function testAJsonScalarIsNotAnImportFile(): void
    {
        file_put_contents($this->directory . '/scalar.json', '42');
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $this->import($tester));
        self::assertStringContainsString('Failed to load data from source', $tester->getDisplay());
        self::assertSame(0, $this->counts()['cards']);
    }

    public function testAnEmptyDirectorySucceedsWithoutImportingAnything(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $this->import($tester));
        self::assertStringContainsString('Executing for files in ' . realpath($this->directory), $tester->getDisplay());
        self::assertStringNotContainsString('Successfully loaded', $tester->getDisplay());
        self::assertSame(0, $this->counts()['cards']);
    }

    public function testAMissingRootDirectoryIsRejected(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute([
            '--root' => $this->directory . '/does-not-exist',
            '--language' => self::LANGUAGE,
        ]));
        self::assertStringContainsString('Invalid root directory.', $tester->getDisplay());
    }

    public function testWithoutARootOptionTheCommandFails(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Invalid root directory.', $tester->getDisplay());
    }

    private function import(CommandTester $tester): int
    {
        return $tester->execute([
            '--root' => $this->directory,
            '--language' => self::LANGUAGE,
        ]);
    }

    private function tester(): CommandTester
    {
        $kernel = self::$kernel;
        \assert($kernel instanceof \Symfony\Component\HttpKernel\KernelInterface);
        $application = new Application($kernel);

        return new CommandTester($application->find('app:load-tcg-cards'));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $name, string $code, string $rarity): array
    {
        return [
            'name' => $name,
            'code' => $code,
            'rarity' => $rarity,
            'image' => '/demo/images/sample-' . strtolower(substr($name, -1)) . '.png',
            'expansion' => 'Sample Set One',
            'set' => 'TS1',
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function writeCards(string $file, array $rows): void
    {
        file_put_contents($this->directory . '/' . $file, json_encode($rows, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{games: int, sets: int, cards: int, 'set cards': int, documents: int}
     */
    private function counts(): array
    {
        $count = fn (string $sql): int => $this->scalar($sql);

        return [
            'games' => $count("SELECT COUNT(*) FROM tcg_game WHERE language = 'xx'"),
            'sets' => $count("SELECT COUNT(*) FROM tcg_set WHERE code = 'TS1'"),
            'cards' => $count("SELECT COUNT(*) FROM tcg_card WHERE card_number LIKE 'TS1/%'"),
            'set cards' => $count("SELECT COUNT(*) FROM tcg_set_tcg_card j JOIN tcg_set s ON s.id = j.tcg_set_id WHERE s.code = 'TS1'"),
            'documents' => $this->dm()->getDocumentCollection(TcgCardDocument::class)->countDocuments([
                'findId' => new \MongoDB\BSON\Regex('^TS1/'),
            ]),
        ];
    }

    private function scalar(string $sql): int
    {
        $value = $this->connection()->fetchOne($sql);

        return \is_int($value) || \is_string($value) ? (int) $value : 0;
    }

    /**
     * @return list<string>
     */
    private function files(string $directory): array
    {
        $files = glob($directory . '/*');

        return $files === false ? [] : $files;
    }

    private function findDocument(string $findId): ?TcgCardDocument
    {
        $this->dm()->clear();
        $document = $this->dm()->getRepository(TcgCardDocument::class)->findOneBy([
            'findId' => $findId,
        ]);

        return $document instanceof TcgCardDocument ? $document : null;
    }

    private function cleanUp(): void
    {
        $this->em()->clear();
        $connection = $this->connection();
        $connection->executeStatement("DELETE FROM tcg_set WHERE code = 'TS1'");
        $connection->executeStatement("DELETE FROM tcg_game WHERE language = 'xx'");
        $connection->executeStatement("DELETE FROM tcg_card WHERE card_number LIKE 'TS1/%'");
        $this->dm()->getDocumentCollection(TcgCardDocument::class)->deleteMany([
            'findId' => new \MongoDB\BSON\Regex('^TS1/'),
        ]);
        $this->dm()->clear();
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }

    private function dm(): DocumentManager
    {
        $dm = self::getContainer()->get(DocumentManager::class);
        \assert($dm instanceof DocumentManager);

        return $dm;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);

        return $connection;
    }
}
