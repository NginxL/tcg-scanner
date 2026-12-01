<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Import\Console\EnsureMongoIndexesCommand;
use App\Shared\TcgCard\Document\TcgCard;
use Doctrine\ODM\MongoDB\DocumentManager;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(EnsureMongoIndexesCommand::class)]
final class EnsureMongoIndexesCommandTest extends KernelTestCase
{
    public function testCreatesTheUniqueFindIdIndexAndTheVectorSearchIndex(): void
    {
        $kernel = self::bootKernel();
        $dm = self::getContainer()->get(DocumentManager::class);
        \assert($dm instanceof DocumentManager);
        $collection = $dm->getDocumentCollection(TcgCard::class);
        $collection->drop();
        // let the search engine settle on the dropped collection before the index is requested again
        sleep(2);

        $tester = new CommandTester(new Application($kernel)->find('app:mongo:ensure-indexes'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('MongoDB indexes ensured successfully.', $tester->getDisplay());

        $unique = [];
        foreach ($collection->listIndexes() as $index) {
            if ($index->isUnique()) {
                $unique[] = array_keys($index->getKey());
            }
        }
        self::assertContains(['findId'], $unique, 'findId must be a unique index');

        $searchIndexTypes = [];
        foreach ($collection->listSearchIndexes() as $searchIndex) {
            $row = json_decode(json_encode($searchIndex, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
            if (\is_array($row) && \is_string($row['type'] ?? null)) {
                $searchIndexTypes[] = $row['type'];
            }
        }
        self::assertContains('vectorSearch', $searchIndexTypes);

        // running it again is harmless
        self::assertSame(Command::SUCCESS, $tester->execute([]));

        // Other tests drop and rebuild the collection: hand it over with a queryable index, never one that is still
        // being built (the local search engine gets stuck when an index is dropped in that state).
        $dm->getSchemaManager()->waitForSearchIndexes([TcgCard::class], 30_000);
    }
}
