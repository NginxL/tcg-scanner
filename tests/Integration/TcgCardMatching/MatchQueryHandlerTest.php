<?php

declare(strict_types=1);

namespace App\Tests\Integration\TcgCardMatching;

use App\Shared\TcgCard\Document\TcgCard;
use App\TcgCardMatching\Budget\UnlimitedRecognitionBudget;
use App\TcgCardMatching\Document\MatchCandidate;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Query\MatchQuery;
use App\TcgCardMatching\Query\MatchQueryHandler;
use App\Tests\Stub\FixedVectorizer;
use Doctrine\ODM\MongoDB\DocumentManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(MatchQueryHandler::class)]
#[UsesClass(MatchQuery::class)]
#[UsesClass(MatchPolicy::class)]
#[UsesClass(UnlimitedRecognitionBudget::class)]
final class MatchQueryHandlerTest extends KernelTestCase
{
    private const int WEAKER_CARDS = 6;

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
        // Six weaker cards: the dot product with the query vector is 0.9, 0.8 ... 0.4, so the scores are 0.95 ... 0.7
        for ($rank = 1; $rank <= self::WEAKER_CARDS; ++$rank) {
            $dm->persist(new TcgCard(
                findId: \sprintf('TEST-K%d RR', $rank),
                summary: 'Weaker test card ' . $rank,
                imageUrls: [],
                embeddingVector: self::vectorWithDotProduct(1.0 - $rank / 10),
            ));
        }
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

        self::assertNotSame([], $result, 'Expected at least one match candidate');

        $first = $result[0];
        self::assertInstanceOf(MatchCandidate::class, $first);
        self::assertSame('TEST-001 RR', $first->tcgCard->findId);
        self::assertGreaterThan(0.5, $first->score, 'Expected high dot-product score for identical vectors');
    }

    public function testAsksForAtMostTheConfiguredNumberOfCandidatesBestFirst(): void
    {
        $handler = $this->handlerWith(new MatchPolicy(maxCandidates: 3));

        $result = $handler(new MatchQuery('Cinder Fox test card', null));

        self::assertSame(['TEST-001 RR', 'TEST-K1 RR', 'TEST-K2 RR'], array_map(static fn (MatchCandidate $c): string => $c->tcgCard->findId, $result));
        foreach ([1.0, 0.95, 0.9] as $index => $score) {
            self::assertEqualsWithDelta($score, ($result[$index] ?? self::fail('Candidate ' . $index . ' is missing'))->score, 1e-6);
        }
    }

    public function testTheDefaultReturnsTheFiveBestOfSevenCards(): void
    {
        $result = $this->handlerWith(new MatchPolicy())(new MatchQuery('Cinder Fox test card', null));

        self::assertCount(MatchPolicy::DEFAULT_MAX_CANDIDATES, $result);
    }

    public function testTheLargestCountReturnsEveryCard(): void
    {
        $result = $this->handlerWith(new MatchPolicy(maxCandidates: MatchPolicy::MAX_CANDIDATES_LIMIT))(new MatchQuery('Cinder Fox test card', null));

        self::assertCount(self::WEAKER_CARDS + 1, $result);
    }

    private function handlerWith(MatchPolicy $policy): MatchQueryHandler
    {
        return new MatchQueryHandler(
            new FixedVectorizer(),
            self::getContainer()->get(DocumentManager::class),
            new NullLogger(),
            new UnlimitedRecognitionBudget(),
            $policy,
        );
    }

    /**
     * A unit vector whose dot product with the vector of FixedVectorizer is $dot (Atlas scores it (1 + $dot) / 2).
     *
     * @return list<float>
     */
    private static function vectorWithDotProduct(float $dot): array
    {
        $vector = array_fill(0, 1024, 0.0);
        $vector[0] = $dot;
        $vector[1] = sqrt(1.0 - $dot ** 2);

        return $vector;
    }
}
