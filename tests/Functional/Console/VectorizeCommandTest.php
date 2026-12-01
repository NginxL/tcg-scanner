<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Import\TcgCard\Console\VectorizeCommand;
use App\Shared\TcgCard\Document\TcgCard;
use App\TcgCardMatching\Budget\RecognitionBudgetInterface;
use App\Tests\Stub\RecordingVectorizer;
use Doctrine\ODM\MongoDB\DocumentManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(VectorizeCommand::class)]
#[UsesClass(RecordingVectorizer::class)]
final class VectorizeCommandTest extends KernelTestCase
{
    private DocumentManager $dm;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $dm = self::getContainer()->get(DocumentManager::class);
        \assert($dm instanceof DocumentManager);
        $this->dm = $dm;
        $this->dropCards();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->dropCards();
        parent::tearDown();
    }

    public function testVectorizesAllCardsInChunks(): void
    {
        $this->seed(5);
        $vectorizer = $this->vectorizer(failOnCall: null);

        $tester = new CommandTester(new VectorizeCommand($this->dm, $vectorizer));

        self::assertSame(Command::SUCCESS, $tester->execute([
            '--chunk-size' => '2',
        ]));
        self::assertSame([2, 2, 1], $vectorizer->chunkSizes());
        self::assertSame(5, $this->countWithEmbedding());
    }

    /**
     * The operator's import is a deliberate action and exempt from the daily cap of the web app: it talks to the
     * vectorizer directly and takes nothing from the budget, even when the budget refuses everything.
     */
    public function testImportIsNotCountedAgainstTheDailyBudget(): void
    {
        $this->seed(3);
        $vectorizer = $this->vectorizer(failOnCall: null);
        $tester = new CommandTester(new VectorizeCommand($this->dm, $vectorizer));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame([3], $vectorizer->chunkSizes());

        $dependencies = array_map(
            static fn (\ReflectionParameter $p): string => (string) $p->getType(),
            new \ReflectionMethod(VectorizeCommand::class, '__construct')->getParameters(),
        );
        self::assertNotContains(RecognitionBudgetInterface::class, $dependencies);
    }

    public function testFailingChunkIsReportedAndTheNextOneStillRuns(): void
    {
        $this->seed(5);
        $vectorizer = $this->vectorizer(failOnCall: 2);

        $tester = new CommandTester(new VectorizeCommand($this->dm, $vectorizer));

        self::assertSame(Command::FAILURE, $tester->execute([
            '--chunk-size' => '2',
        ]));
        self::assertSame([2, 2, 1], $vectorizer->chunkSizes(), 'the third chunk must run after the second one failed');
        self::assertSame(3, $this->countWithEmbedding());
        self::assertStringContainsString('Chunk 2 (2 cards', $tester->getDisplay());
        self::assertStringContainsString('API quota exhausted', $tester->getDisplay());
    }

    public function testDefaultChunkSizeIsFifty(): void
    {
        $this->seed(3);
        $vectorizer = $this->vectorizer(failOnCall: null);

        $tester = new CommandTester(new VectorizeCommand($this->dm, $vectorizer));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame([3], $vectorizer->chunkSizes());
    }

    public function testRegexLimitsTheCards(): void
    {
        $this->seed(3);
        $vectorizer = $this->vectorizer(failOnCall: null);

        $tester = new CommandTester(new VectorizeCommand($this->dm, $vectorizer));

        self::assertSame(Command::SUCCESS, $tester->execute([
            '--regex' => 'VEC-001',
        ]));
        self::assertSame([1], $vectorizer->chunkSizes());
    }

    #[DataProvider('invalidChunkSizes')]
    public function testInvalidChunkSizeIsRejected(string $value): void
    {
        $tester = new CommandTester(new VectorizeCommand($this->dm, $this->vectorizer(failOnCall: null)));

        self::assertSame(Command::INVALID, $tester->execute([
            '--chunk-size' => $value,
        ]));
        self::assertStringContainsString('--chunk-size must be a positive integer', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidChunkSizes(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'text' => ['many'];
    }

    private function seed(int $count): void
    {
        for ($i = 1; $i <= $count; ++$i) {
            $this->dm->persist(new TcgCard(sprintf('VEC-%03d', $i), 'Cinder Fox ' . $i, []));
        }
        $this->dm->flush();
        $this->dm->clear();
    }

    private function countWithEmbedding(): int
    {
        $this->dm->clear();

        return $this->dm->getDocumentCollection(TcgCard::class)->countDocuments([
            'embeddingVector' => [
                '$ne' => null,
            ],
        ]);
    }

    private function dropCards(): void
    {
        $this->dm->getDocumentDatabase(TcgCard::class)->selectCollection('tcg_cards')->drop();
    }

    private function vectorizer(?int $failOnCall): RecordingVectorizer
    {
        return new RecordingVectorizer($failOnCall);
    }
}
