<?php

declare(strict_types=1);

namespace App\Tests\Integration\TcgCardMatching;

use App\Shared\TcgCard\Document\TcgCard;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\Query\MatchQuery;
use App\TcgCardMatching\Query\MatchQueryHandler;
use App\Tests\Stub\FixedVectorizer;
use Doctrine\ODM\MongoDB\DocumentManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(MatchQueryHandler::class)]
#[UsesClass(MatchQuery::class)]
#[UsesClass(FixedVectorizer::class)]
final class MatchQueryHandlerTest extends KernelTestCase
{
    /**
     * Seed the card and build the vector search index once for the entire class.
     *
     * Key ordering rule: seed the document FIRST, then create the index.
     * This ensures the document is in the initial index build so it is searchable
     * the moment waitForSearchIndexes returns.
     *
     * A stabilization sleep after the collection drop prevents Atlas Local from
     * reusing cached index state from a previous class's index activity and
     * incorrectly reporting READY before the new document is indexed.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::bootKernel();
        $dm = self::getContainer()->get(DocumentManager::class);

        $db = $dm->getDocumentDatabase(TcgCard::class);
        $db->selectCollection('tcg_cards')->drop();
        $db->selectCollection('match_query_results')->drop();

        // Allow Atlas Local to fully process the drop before starting a new index build
        sleep(2);

        // Seed first so the document is part of the initial index build
        $card = new TcgCard(
            findId: 'TEST-001 RR',
            summary: 'Test Cinder Fox card for vector search integration test',
            imageUrls: [],
            embeddingVector: FixedVectorizer::vectorData(),
        );
        $dm->persist($card);
        $dm->flush();
        $dm->clear();

        $schemaManager = $dm->getSchemaManager();
        $schemaManager->ensureIndexes();
        $schemaManager->createSearchIndexes();
        // Target TcgCard specifically — null iterates all mapped classes including ones without search indexes
        $schemaManager->waitForSearchIndexes([TcgCard::class], 30_000);

        self::ensureKernelShutdown();
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::bootKernel();
        $dm = self::getContainer()->get(DocumentManager::class);
        $db = $dm->getDocumentDatabase(TcgCard::class);
        $db->selectCollection('tcg_cards')->drop();
        $db->selectCollection('match_query_results')->drop();
        self::ensureKernelShutdown();

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        self::bootKernel();
        // MongoDB is managed by setUpBeforeClass / tearDownAfterClass — no per-test drop or seed
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    public function testMatchReturnsSeededCard(): void
    {
        $handler = self::getContainer()->get(MatchQueryHandler::class);

        $result = $handler(new MatchQuery('Cinder Fox test card', null));

        self::assertFalse($result->rawMatches->isEmpty(), 'Expected at least one match candidate');

        $first = $result->rawMatches->first();
        self::assertInstanceOf(MatchCandidate::class, $first);
        self::assertSame('TEST-001 RR', $first->tcgCard->findId);
        self::assertGreaterThan(0.5, $first->score, 'Expected high dot-product score for identical vectors');
    }
}
