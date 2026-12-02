<?php

declare(strict_types=1);

namespace App\Tests\Integration\TcgCardMatching\Evaluation;

use App\Shared\TcgCard\Document\TcgCard as TcgCardDocument;
use App\Shared\TcgCard\Entity\TcgCard as TcgCardEntity;
use App\Shared\TcgCard\Entity\TcgGame;
use App\Shared\TcgCard\Entity\TcgSet;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\TcgCardMatching\Console\EvaluateRecognitionCommand;
use App\TcgCardMatching\Evaluation\CountingRecognitionBudget;
use App\TcgCardMatching\Evaluation\MongoEmbeddedCardCatalog;
use App\TcgCardMatching\Evaluation\RecognitionEvaluator;
use App\TcgCardMatching\Evaluation\SampleSet\CardImageDownloader;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Query\MatchQueryHandler;
use App\Tests\Stub\FixedVectorizer;
use App\Tests\Support\At;
use App\Tests\Support\TestImages;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The evaluation against the real services: MongoDB with its vector search index, the real MatchQueryHandler (with the
 * FixedVectorizer stub of the test environment: every photo is embedded as the unit vector e0, no paid call), the
 * service wiring of config/services.yaml and the Postgres query of --game.
 *
 * Dot product scores of the stub vector e0 (Atlas: (1 + dot) / 2): card A 1.0, B 0.8, C 0.5, D 0.0.
 */
#[CoversClass(EvaluateRecognitionCommand::class)]
#[CoversClass(MongoEmbeddedCardCatalog::class)]
final class RecognitionEvaluationIntegrationTest extends KernelTestCase
{
    private const string A = 'EV1/001 SR';

    private const string B = 'EV1/002 SR';

    private const string C = 'EV1/003 R';

    private const string D = 'EV1/004 C';

    private const string NO_EMBEDDING = 'EV1/005 C';

    private const string GAME = 'Evaluation Test Game';

    private string $directory;

    private KernelInterface $appKernel;

    /**
     * Key ordering rule of the other search tests: documents first, then the index, then wait for it (see
     * MatchQueryHandlerTest); the collection is dropped once, never by a single test.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::bootKernel();
        $dm = self::getContainer()->get(DocumentManager::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($dm instanceof DocumentManager && $em instanceof EntityManagerInterface);

        $dm->getDocumentDatabase(TcgCardDocument::class)->selectCollection('tcg_cards')->drop();
        sleep(2);
        $e0 = FixedVectorizer::vectorData();
        foreach ([
            self::A => $e0,
            self::B => self::vector(0.6, 0.8),
            self::C => self::vector(0.0, 1.0),
            self::D => self::vector(-1.0, 0.0),
            self::NO_EMBEDDING => null,
        ] as $findId => $vector) {
            $dm->persist(new TcgCardDocument($findId, 'Sample Card', ['https://images.example.com/' . rawurlencode($findId) . '.png'], $vector));
        }
        $dm->flush();
        $dm->clear();
        $schema = $dm->getSchemaManager();
        $schema->ensureIndexes();
        $schema->createSearchIndexes();
        $schema->waitForSearchIndexes([TcgCardDocument::class], 30_000);

        self::seedGame($em);
        self::ensureKernelShutdown();
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::bootKernel();
        $dm = self::getContainer()->get(DocumentManager::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($dm instanceof DocumentManager && $em instanceof EntityManagerInterface);
        $dm->getDocumentDatabase(TcgCardDocument::class)->selectCollection('tcg_cards')->drop();
        self::removeGame($em);
        self::ensureKernelShutdown();

        parent::tearDownAfterClass();
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->appKernel = self::bootKernel();
        $this->directory = sys_get_temp_dir() . '/evaluation-integration-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testEvaluatesPhotosAgainstTheRealMatcherAndCountsTheCalls(): void
    {
        $this->photos([['a.jpg', self::A], ['b.jpg', self::B], ['c.jpg', self::C], ['d.jpg', self::D]]);
        $tester = new CommandTester(new Application($this->appKernel)->find('app:recognition:evaluate'));

        $status = $tester->execute([
            'directory' => $this->directory,
            '--report' => $this->directory . '/report.json',
            '--top' => '3',
            '--embedding-cache' => $this->directory . '/cache',
        ], [
            'interactive' => false,
        ]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        $display = $tester->getDisplay();
        self::assertStringContainsString('Results: 4 photos answered', $display);
        self::assertMatchesRegularExpression('/top-1\)\s+1\s+25\.0 %/', $display, 'only photo a has its card first');
        self::assertMatchesRegularExpression('/best 3 \(top-3\)\s+3\s+75\.0 %/', $display);
        self::assertMatchesRegularExpression('/top-5\)\s+4\s+100\.0 %/', $display);
        self::assertStringContainsString('Paid Voyage calls made: 4', $display);

        $rows = json_decode((string) file_get_contents($this->directory . '/report.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($rows);
        self::assertSame([1, 2, 3, 4], array_column($rows, 'rank_of_expected'));
        self::assertSame([self::A, self::A, self::A, self::A], array_column($rows, 'top1'));
        $scores = array_column($rows, 'expected_score');
        foreach ([1.0, 0.8, 0.5, 0.0] as $index => $expectedScore) {
            self::assertEqualsWithDelta($expectedScore, At::of($scores, $index), 0.001);
        }
    }

    public function testASecondRunAnswersFromTheCacheAndMakesNoCallAtAll(): void
    {
        $this->photos([['a.jpg', self::A], ['b.jpg', self::B]]);
        $options = [
            'directory' => $this->directory,
            '--embedding-cache' => $this->directory . '/cache',
        ];
        new CommandTester(new Application($this->appKernel)->find('app:recognition:evaluate'))->execute($options, [
            'interactive' => false,
        ]);
        $counter = self::getContainer()->get(CountingRecognitionBudget::class);
        self::assertInstanceOf(CountingRecognitionBudget::class, $counter);
        self::assertSame(2, $counter->calls());

        $tester = new CommandTester(new Application($this->appKernel)->find('app:recognition:evaluate'));
        $status = $tester->execute($options, [
            'interactive' => false,
        ]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertSame(2, $counter->calls(), 'no further call: both photos were in the cache');
        self::assertStringContainsString('This run makes 0 paid Voyage embedding calls', $tester->getDisplay());
        self::assertMatchesRegularExpression('/top-1\)\s+1\s+50\.0 %/', $tester->getDisplay());
    }

    public function testTheEvaluationMatcherCountsInsteadOfUsingTheDailyBudgetOfTheWebApp(): void
    {
        $evaluation = self::getContainer()->get('app.evaluation_matcher');
        $web = self::getContainer()->get(MatchQueryHandler::class);
        self::assertInstanceOf(MatchQueryHandler::class, $evaluation);
        self::assertInstanceOf(MatchQueryHandler::class, $web);
        self::assertNotSame($evaluation, $web);

        $budget = (static fn (MatchQueryHandler $handler): mixed => new \ReflectionProperty(MatchQueryHandler::class, 'budget')->getValue($handler));
        self::assertInstanceOf(CountingRecognitionBudget::class, $budget($evaluation));
        self::assertNotInstanceOf(CountingRecognitionBudget::class, $budget($web), 'the web app keeps its daily cap');
    }

    public function testTheEvaluationMatcherAsksForTenCandidatesWhateverTheWebShows(): void
    {
        $evaluation = self::getContainer()->get('app.evaluation_matcher');
        $web = self::getContainer()->get(MatchQueryHandler::class);
        self::assertInstanceOf(MatchQueryHandler::class, $evaluation);
        self::assertInstanceOf(MatchQueryHandler::class, $web);

        $policy = (static fn (MatchQueryHandler $handler): mixed => new \ReflectionProperty(MatchQueryHandler::class, 'policy')->getValue($handler));
        $evaluationPolicy = $policy($evaluation);
        $webPolicy = $policy($web);
        self::assertInstanceOf(MatchPolicy::class, $evaluationPolicy);
        self::assertInstanceOf(MatchPolicy::class, $webPolicy);
        self::assertSame(RecognitionEvaluator::CANDIDATES, $evaluationPolicy->maxCandidates);
        self::assertSame(10, $evaluationPolicy->maxCandidates);
        self::assertSame($webPolicy->minScore, $evaluationPolicy->minScore, 'the other settings are those of the web');
        self::assertSame($webPolicy->autoSaveMargin, $evaluationPolicy->autoSaveMargin);
    }

    public function testDownloaderOfTheSampleSetUsesTheClientThatRefusesPrivateNetworks(): void
    {
        $downloader = self::getContainer()->get(CardImageDownloader::class);
        self::assertInstanceOf(CardImageDownloader::class, $downloader);

        $client = new \ReflectionProperty(CardImageDownloader::class, 'client')->getValue($downloader);

        self::assertInstanceOf(NoPrivateNetworkHttpClient::class, $client);
    }

    public function testManifestProblemsAreFoundAgainstTheRealCardStore(): void
    {
        $this->photos([['a.jpg', self::A], ['b.jpg', self::NO_EMBEDDING], ['c.jpg', 'EV1/999 X']]);
        $tester = new CommandTester(new Application($this->appKernel)->find('app:recognition:evaluate'));

        $status = $tester->execute([
            'directory' => $this->directory,
        ], [
            'interactive' => false,
        ]);

        self::assertSame(Command::INVALID, $status);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('the card "EV1/005 C" has no embedding yet', $display);
        self::assertStringContainsString('the card "EV1/999 X" does not exist', $display);
        self::assertStringNotContainsString('Paid Voyage calls made', $display);
    }

    public function testCatalogKnowsTheCardsTheirEmbeddingAndTheSearchIndex(): void
    {
        $catalog = $this->catalog();

        self::assertTrue($catalog->isSearchIndexQueryable());
        self::assertSame(4, $catalog->countEmbedded());
        self::assertSame([
            self::A => true,
            self::NO_EMBEDDING => false,
        ], $catalog->lookup([self::A, self::NO_EMBEDDING, 'EV1/999 X']));
        self::assertSame([self::A, self::B, self::C, self::D], $catalog->embeddedFindIds(null));
        self::assertSame('https://images.example.com/EV1%2F001%20SR.png', $catalog->firstImageUrl(self::A));
        self::assertNull($catalog->firstImageUrl('EV1/999 X'));
    }

    public function testCatalogLimitsTheCardsToOneGame(): void
    {
        $catalog = $this->catalog();

        self::assertSame([self::A, self::B], $catalog->embeddedFindIds(self::GAME));
        self::assertSame([], $catalog->embeddedFindIds('A Game Nobody Imported'));
    }

    /**
     * @return list<float>
     */
    private static function vector(float $first, float $second): array
    {
        return [$first, $second, ...array_fill(0, 1022, 0.0)];
    }

    private static function seedGame(EntityManagerInterface $em): void
    {
        self::removeGame($em);
        $game = new TcgGame()->setName(self::GAME)->setLanguage('EN')->setLogo('logo.png');
        $set = new TcgSet()->setName('Evaluation Set')->setCode('EVT')->setTcgGame($game);
        $em->persist($game);
        $em->persist($set);
        foreach ([self::A, self::B] as $findId) {
            $number = (string) strstr($findId, ' ', true);
            $rarity = ltrim((string) strstr($findId, ' '));
            $card = new TcgCardEntity()->setName('Sample Card')->setCardNumber(new CardNumber($number))->setRarity(new Rarity($rarity));
            $em->persist($card);
            $set->addCard($card);
        }
        $em->flush();
    }

    private static function removeGame(EntityManagerInterface $em): void
    {
        foreach ($em->getRepository(TcgSet::class)->findBy([
            'code' => 'EVT',
        ]) as $set) {
            foreach ($set->getCards() as $card) {
                $em->remove($card);
            }
            $em->remove($set);
        }
        $em->flush();
        foreach ($em->getRepository(TcgGame::class)->findBy([
            'name' => self::GAME,
        ]) as $game) {
            $em->remove($game);
        }
        $em->flush();
    }

    /**
     * @param list<array{string, string}> $photos file name and expected card
     */
    private function photos(array $photos): void
    {
        $rows = "file,find_id\n";
        foreach ($photos as $index => [$file, $findId]) {
            // Different photos: the answer cache keys on the bytes of the prepared photo
            file_put_contents($this->directory . '/' . $file, TestImages::jpeg(240 + $index * 8, 336));
            $rows .= $file . ',' . $findId . "\n";
        }
        file_put_contents($this->directory . '/manifest.csv', $rows);
    }

    private function catalog(): MongoEmbeddedCardCatalog
    {
        $catalog = self::getContainer()->get(MongoEmbeddedCardCatalog::class);
        \assert($catalog instanceof MongoEmbeddedCardCatalog);

        return $catalog;
    }
}
