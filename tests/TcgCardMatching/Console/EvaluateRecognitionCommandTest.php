<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Console;

use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\Shared\TcgCard\ValueObject\CardNumber;
use App\Shared\TcgCard\ValueObject\Rarity;
use App\TcgCardMatching\Budget\RecognitionBudgetInterface;
use App\TcgCardMatching\Console\EvaluateRecognitionCommand;
use App\TcgCardMatching\Evaluation\CountingRecognitionBudget;
use App\TcgCardMatching\Evaluation\EmbeddedCardCatalogInterface;
use App\TcgCardMatching\Evaluation\EvaluationOptionsFactory;
use App\TcgCardMatching\Evaluation\Manifest\ManifestReader;
use App\TcgCardMatching\Evaluation\Manifest\PhotoInspector;
use App\TcgCardMatching\Evaluation\PhotoPreparer;
use App\TcgCardMatching\Evaluation\RecognitionEvaluator;
use App\TcgCardMatching\Evaluation\Report\ReportWriter;
use App\TcgCardMatching\Evaluation\Report\SummaryPrinter;
use App\TcgCardMatching\Evaluation\Statistics\EvaluationStatistics;
use App\TcgCardMatching\Exception\VectorizationFailedException;
use App\TcgCardMatching\MatchPolicy;
use App\TcgCardMatching\Rerank\CandidateRerankerInterface;
use App\TcgCardMatching\Rerank\ChainRerankerFactory;
use App\TcgCardMatching\Rerank\RerankSettings;
use App\Tests\Stub\ArrayCardCatalog;
use App\Tests\Stub\ScriptedCardMatcher;
use App\Tests\Stub\ScriptedLlmPlatform;
use App\Tests\Stub\ScriptedReranker;
use App\Tests\Support\StubbedLlmReranker;
use App\Tests\Support\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\CsvEncoder;

#[CoversClass(EvaluateRecognitionCommand::class)]
#[UsesClass(CountingRecognitionBudget::class)]
#[UsesClass(ManifestReader::class)]
#[UsesClass(PhotoInspector::class)]
#[UsesClass(PhotoPreparer::class)]
#[UsesClass(RecognitionEvaluator::class)]
#[UsesClass(ReportWriter::class)]
#[UsesClass(SummaryPrinter::class)]
#[UsesClass(EvaluationStatistics::class)]
final class EvaluateRecognitionCommandTest extends TestCase
{
    private string $directory;

    private string $projectDir;

    private CountingRecognitionBudget $budget;

    private ScriptedCardMatcher $matcher;

    #[\Override]
    protected function setUp(): void
    {
        $this->budget = new CountingRecognitionBudget();
        $this->matcher = new ScriptedCardMatcher([]);
        $this->directory = sys_get_temp_dir() . '/evaluate-command-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->projectDir = $this->directory . '-project';
        // Four photos; the file name order (a, b, c, d) is the order of the calls
        foreach (['a', 'b', 'c', 'd'] as $i => $name) {
            file_put_contents($this->directory . '/' . $name . '.jpg', TestImages::jpeg(100 + $i * 10, 140));
        }
        file_put_contents($this->directory . '/manifest.csv', "file,find_id\nd.jpg,SAMPLE/001 SR\nb.jpg,SAMPLE/002 R\na.jpg,SAMPLE/001 SR\nc.jpg,SAMPLE/002 R\n");
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove([$this->directory, $this->projectDir]);
    }

    public function testPrintsTheNumbersAndTheCallsItMade(): void
    {
        $tester = $this->tester($this->script());

        self::assertSame(Command::SUCCESS, $this->execute($tester));

        $display = $tester->getDisplay();
        self::assertStringContainsString('This run makes 4 paid Voyage embedding calls', $display);
        self::assertStringContainsString('Results: 4 photos answered', $display);
        self::assertStringContainsString('Right card is the best candidate (top-1)', $display);
        self::assertMatchesRegularExpression('/top-1\)\s+2\s+50\.0 %/', $display);
        self::assertMatchesRegularExpression('/top-5\)\s+3\s+75\.0 %/', $display);
        self::assertStringContainsString('Score of the right card', $display);
        self::assertStringContainsString('Score of the best wrong card', $display);
        self::assertStringContainsString('If the auto-save score were X', $display);
        self::assertStringContainsString('Paid Voyage calls made: 4', $display);
        self::assertSame(4, $this->budget->calls());
    }

    public function testAsksInFileNameOrderNoMatterHowTheManifestIsOrdered(): void
    {
        $tester = $this->tester($this->script());
        $report = $this->directory . '/report.csv';

        $this->execute($tester, [
            '--report' => $report,
        ]);

        $lines = explode("\r\n", rtrim((string) file_get_contents($report), "\r\n"));
        self::assertSame(['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg'], array_map(static fn (string $line): string => explode(',', $line)[0], \array_slice($lines, 1)));
    }

    public function testLimitTakesTheFirstPhotosInFileNameOrder(): void
    {
        $tester = $this->tester($this->script());
        $report = $this->directory . '/report.json';

        $this->execute($tester, [
            '--limit' => '2',
            '--report' => $report,
        ]);

        $rows = json_decode((string) file_get_contents($report), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($rows);
        self::assertSame(['a.jpg', 'b.jpg'], array_column($rows, 'file'));
        self::assertSame(2, $this->budget->calls());
        self::assertStringContainsString('This run makes 2 paid', $tester->getDisplay());
    }

    public function testTopOptionAddsARow(): void
    {
        $tester = $this->tester($this->script());

        $this->execute($tester, [
            '--top' => '2',
        ]);

        self::assertMatchesRegularExpression('/best 2 \(top-2\)\s+3\s+75\.0 %/', $tester->getDisplay());
    }

    public function testReportsEveryManifestProblemAndMakesNoCall(): void
    {
        file_put_contents($this->directory . '/manifest.csv', "file,find_id\na.jpg,SAMPLE/001 SR\nmissing.jpg,SAMPLE/002 R\nb.jpg,SAMPLE/999 X\n");
        $tester = $this->tester($this->script());

        self::assertSame(Command::INVALID, $this->execute($tester));

        $display = $tester->getDisplay();
        self::assertStringContainsString('nothing was sent to Voyage', $display);
        self::assertStringContainsString('Line 3: the file "missing.jpg" does not exist.', $display);
        self::assertStringContainsString('Line 4: the card "SAMPLE/999 X" does not exist', $display);
        self::assertSame([], $this->matcher->queries());
        self::assertSame(0, $this->budget->calls());
    }

    public function testRefusesMoreCallsThanMaxCallsAndMakesNoCall(): void
    {
        $tester = $this->tester($this->script());

        self::assertSame(Command::FAILURE, $this->execute($tester, [
            '--max-calls' => '3',
        ]));

        self::assertStringContainsString('Refusing 4 calls, more than --max-calls=3', $tester->getDisplay());
        self::assertSame(0, $this->budget->calls());
    }

    public function testMaxCallsAllowsExactlyThatManyPhotos(): void
    {
        $tester = $this->tester($this->script());

        self::assertSame(Command::SUCCESS, $this->execute($tester, [
            '--max-calls' => '4',
        ]));
        self::assertSame(4, $this->budget->calls());
    }

    public function testDefaultMaxCallsIsThreeHundred(): void
    {
        for ($i = 0; $i < 301; ++$i) {
            // Different photos: copies of one photo cost a single call
            file_put_contents(\sprintf('%s/photo-%03d.jpg', $this->directory, $i), TestImages::jpeg(40 + $i, 56));
        }
        $rows = implode('', array_map(static fn (int $i): string => \sprintf("photo-%03d.jpg,SAMPLE/001 SR\n", $i), range(0, 300)));
        file_put_contents($this->directory . '/manifest.csv', "file,find_id\n" . $rows);
        $tester = $this->tester([]);

        self::assertSame(Command::FAILURE, $this->execute($tester));

        self::assertStringContainsString('Refusing 301 calls, more than --max-calls=300', $tester->getDisplay());
        self::assertSame(0, $this->budget->calls());
    }

    public function testAsksForConfirmationAndStopsOnNo(): void
    {
        $tester = $this->tester($this->script());
        $tester->setInputs(['no']);

        self::assertSame(Command::FAILURE, $this->execute($tester, [], [
            'interactive' => true,
        ]));

        self::assertStringContainsString('Make 4 paid calls now?', $tester->getDisplay());
        self::assertSame(0, $this->budget->calls());
    }

    public function testRunsAfterYes(): void
    {
        $tester = $this->tester($this->script());
        $tester->setInputs(['yes']);

        self::assertSame(Command::SUCCESS, $this->execute($tester, [], [
            'interactive' => true,
        ]));

        self::assertSame(4, $this->budget->calls());
    }

    public function testNoInteractionDoesNotAsk(): void
    {
        $tester = $this->tester($this->script());

        $this->execute($tester);

        self::assertStringNotContainsString('paid calls now?', $tester->getDisplay());
    }

    public function testDryRunChecksTheFolderAndMakesNoCall(): void
    {
        $tester = $this->tester($this->script());

        self::assertSame(Command::SUCCESS, $this->execute($tester, [
            '--dry-run' => true,
        ]));

        self::assertStringContainsString('This run makes 4 paid', $tester->getDisplay());
        self::assertStringContainsString('Dry run, no call was made', $tester->getDisplay());
        self::assertSame(0, $this->budget->calls());
    }

    public function testRefusesAnEmptyVectorIndexBeforeAnyCall(): void
    {
        $tester = $this->tester($this->script(), new ArrayCardCatalog([
            'SAMPLE/001 SR' => false,
        ]));

        self::assertSame(Command::INVALID, $this->execute($tester));

        self::assertStringContainsString('No card has an embedding', $tester->getDisplay());
        self::assertStringContainsString('ai:store:vectorize', $tester->getDisplay());
        self::assertSame(0, $this->budget->calls());
    }

    public function testRefusesAVectorIndexThatIsNotReadyBeforeAnyCall(): void
    {
        $tester = $this->tester($this->script(), new ArrayCardCatalog([
            'SAMPLE/001 SR' => true,
            'SAMPLE/002 R' => true,
        ], queryable: false));

        self::assertSame(Command::INVALID, $this->execute($tester));

        self::assertStringContainsString('vector search index "default" is not ready yet', $tester->getDisplay());
        self::assertSame(0, $this->budget->calls());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function badOptions(): iterable
    {
        yield 'limit zero' => [[
            '--limit' => '0',
        ], '--limit must be a positive number'];
        yield 'top zero' => [[
            '--top' => '0',
        ], '--top must be between 1 and 10'];
        yield 'top eleven' => [[
            '--top' => '11',
        ], '--top must be between 1 and 10'];
        yield 'max calls zero' => [[
            '--max-calls' => '0',
        ], '--max-calls must be a positive number'];
        yield 'report extension' => [[
            '--report' => 'report.txt',
        ], '--report must end in .csv or .json'];
    }

    /**
     * @param array<string, string> $options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badOptions')]
    public function testRefusesBadOptionsBeforeAnyCall(array $options, string $message): void
    {
        $tester = $this->tester($this->script());

        self::assertSame(Command::INVALID, $this->execute($tester, $options));

        self::assertStringContainsString($message, $tester->getDisplay());
        self::assertSame(0, $this->budget->calls());
    }

    public function testStopsWhenThreePhotosInARowFail(): void
    {
        $failure = VectorizationFailedException::fromPrevious('Failed to vectorize the match query', new \RuntimeException('boom'));
        $tester = $this->tester([
            $failure, $failure, $failure, [
                'SAMPLE/001 SR' => 0.9,
            ]]);

        self::assertSame(Command::FAILURE, $this->execute($tester));

        $display = $tester->getDisplay();
        self::assertStringContainsString('Stopped after 3 of 4 photos', $display);
        self::assertStringContainsString('a.jpg', $display);
        self::assertSame(3, $this->budget->calls());
    }

    public function testWarnsWhenNoPhotoReturnsACandidate(): void
    {
        $tester = $this->tester([[], [], [], []]);

        $this->execute($tester);

        self::assertStringContainsString('No photo returned any candidate', $tester->getDisplay());
    }

    public function testTheCommandDoesNotUseTheDailyBudgetOfTheWebApp(): void
    {
        $dependencies = array_map(
            static fn (\ReflectionParameter $p): string => (string) $p->getType(),
            new \ReflectionMethod(EvaluateRecognitionCommand::class, '__construct')->getParameters(),
        );

        self::assertNotContains(RecognitionBudgetInterface::class, $dependencies);
        self::assertContains(CountingRecognitionBudget::class, $dependencies);
    }

    public function testWritesTheReportAndSaysItStaysOnTheDisk(): void
    {
        $tester = $this->tester($this->script());
        $report = $this->directory . '/out/report.csv';

        $this->execute($tester, [
            '--report' => $report,
        ]);

        self::assertFileExists($report);
        self::assertStringContainsString('stays on your disk', $tester->getDisplay());
    }

    public function testASecondRunOfTheSamePhotosMakesNoPaidCall(): void
    {
        $tester = $this->tester($this->script());
        $this->execute($tester);

        self::assertSame(Command::SUCCESS, $this->execute($tester));

        self::assertSame(4, $this->budget->calls(), 'the second run was answered from the cache');
        self::assertCount(4, $this->matcher->queries());
        self::assertStringContainsString('This run makes 0 paid Voyage embedding calls', $tester->getDisplay());
        self::assertMatchesRegularExpression('/top-1\)\s+2\s+50\.0 %/', $tester->getDisplay());
        self::assertFileExists($this->projectDir . '/var/evaluation-cache');
    }

    public function testTheCallCountAndTheGuardCountOnlyThePhotosThatAreNotInTheCache(): void
    {
        $tester = $this->tester($this->script());
        $this->execute($tester, [
            '--limit' => '2',
        ]);

        $code = $this->execute($tester, [
            '--max-calls' => '2',
        ]);

        self::assertSame(Command::SUCCESS, $code, 'four photos, two of them cached: two calls are within --max-calls=2');
        self::assertSame(4, $this->budget->calls());
        self::assertStringContainsString('This run makes 2 paid Voyage embedding calls (one per photo that is not in the embedding cache; 2 of 4 photos are)', $tester->getDisplay());
    }

    public function testADryRunSaysHowManyCallsTheCacheLeaves(): void
    {
        $tester = $this->tester($this->script());
        $this->execute($tester, [
            '--limit' => '3',
        ]);

        $this->execute($tester, [
            '--dry-run' => true,
        ]);

        self::assertStringContainsString('This run makes 1 paid Voyage embedding calls', $tester->getDisplay());
        self::assertSame(3, $this->budget->calls());
    }

    public function testTheCacheFolderCanBeChosen(): void
    {
        $tester = $this->tester($this->script());
        $folder = $this->projectDir . '/my-cache';

        $this->execute($tester, [
            '--embedding-cache' => $folder,
        ]);

        $files = glob($folder . '/*.json');
        self::assertIsArray($files);
        self::assertCount(4, $files);
        self::assertDirectoryDoesNotExist($this->projectDir . '/var/evaluation-cache');
    }

    public function testAnUnusableCacheFolderStopsBeforeAnyCall(): void
    {
        file_put_contents($this->projectDir . '-file', 'x');
        $tester = $this->tester($this->script());

        $code = $this->execute($tester, [
            '--embedding-cache' => $this->projectDir . '-file/cache',
        ]);

        self::assertSame(Command::INVALID, $code);
        self::assertStringContainsString('--embedding-cache', $tester->getDisplay());
        self::assertSame(0, $this->budget->calls());
        unlink($this->projectDir . '-file');
    }

    public function testWithoutARerankerThereIsNoSecondOpinionSection(): void
    {
        $tester = $this->tester($this->script());

        $this->execute($tester);

        self::assertStringNotContainsString('Second opinion', $tester->getDisplay());
    }

    public function testRerankerAsksOnlyForUnclearPhotosAndCountsRightAndWrongPicks(): void
    {
        // b (0.91 / 0.89) and c (0.92 / 0.90) are not clear; a (0.95 / 0.70) is, d has nothing above 0.85
        $ocr = new ScriptedReranker(['SAMPLE/001 SR', 'SAMPLE/002 R'], 'ocr');
        $tester = $this->tester($this->script(), null, $ocr);
        $report = $this->directory . '/report.csv';

        self::assertSame(Command::SUCCESS, $this->execute($tester, [
            '--reranker' => 'ocr',
            '--report' => $report,
        ]));

        $display = $tester->getDisplay();
        self::assertCount(2, $ocr->asked());
        self::assertMatchesRegularExpression('/Right card is the best candidate, vector search alone\s+2\s+50\.0 %/', $display);
        self::assertMatchesRegularExpression('/Right card is the best candidate, after the second opinion\s+2\s+50\.0 %/', $display);
        self::assertMatchesRegularExpression('/Second opinion asked\s+2\s+50\.0 %/', $display);
        self::assertMatchesRegularExpression('/It picked a card\s+2\s+50\.0 %/', $display);
        self::assertMatchesRegularExpression('/picked the right card\s+1\s+25\.0 %/', $display);
        self::assertMatchesRegularExpression('/picked a wrong card\s+1\s+25\.0 %/', $display);
        self::assertStringContainsString('The same table after the second opinion', $display);
        $lines = explode("\r\n", rtrim((string) file_get_contents($report), "\r\n"));
        self::assertStringContainsString(',ocr,"SAMPLE/001 SR",scripted', $lines[2] ?? '', 'the report row of photo b');
        self::assertStringEndsWith(',,,', $lines[1] ?? '', 'photo a was clear and not asked');
    }

    public function testASecondRunWithARerankerCostsNothingBecauseTheAnswersAreCached(): void
    {
        $tester = $this->tester($this->script(), null, new ScriptedReranker(['SAMPLE/002 R', 'SAMPLE/002 R']));
        $this->execute($tester);

        $this->execute($tester, [
            '--reranker' => 'ocr',
        ]);

        self::assertSame(4, $this->budget->calls());
        self::assertStringContainsString('Second opinion asked', $tester->getDisplay());
    }

    public function testTheLlmRerankerRunsAgainstAScriptedPlatform(): void
    {
        // b (0.91 / 0.89) and c (0.92 / 0.90) are not clear and get asked; a is clear, d has no candidate
        $platform = new ScriptedLlmPlatform([
            StubbedLlmReranker::MODEL => '{"findId": "SAMPLE/002 R", "reason": "same artwork"}',
        ]);
        $tester = $this->tester($this->script(), null, null, StubbedLlmReranker::over($platform));
        $report = $this->directory . '/report.csv';

        self::assertSame(Command::SUCCESS, $this->execute($tester, [
            '--reranker' => 'llm',
            '--report' => $report,
        ]));

        self::assertCount(2, $platform->asked());
        self::assertMatchesRegularExpression('/Second opinion asked\s+2\s+50\.0 %/', $tester->getDisplay());
        self::assertStringContainsString(',llm:openrouter:' . StubbedLlmReranker::MODEL . ',"SAMPLE/002 R","same artwork"', (string) file_get_contents($report));
    }

    public function testARerankerThatThisVersionDoesNotHaveStopsBeforeAnyCall(): void
    {
        $tester = $this->tester($this->script());

        $code = $this->execute($tester, [
            '--reranker' => 'llm',
        ]);

        self::assertSame(Command::INVALID, $code);
        self::assertStringContainsString('"llm"', $tester->getDisplay());
        self::assertSame(0, $this->budget->calls());
    }

    public function testAnInvalidRerankerListStopsBeforeAnyCall(): void
    {
        $tester = $this->tester($this->script());

        $code = $this->execute($tester, [
            '--reranker' => 'vision',
        ]);

        self::assertSame(Command::INVALID, $code);
        self::assertStringContainsString('--reranker is "vision"', $tester->getDisplay());
        self::assertSame(0, $this->budget->calls());
    }

    private function cards(): TcgCardRepositoryInterface
    {
        $repository = self::createStub(TcgCardRepositoryInterface::class);
        $repository->method('findBy')->willReturn([
            new TcgCard()->setName('Sample Card A')->setCardNumber(new CardNumber('SAMPLE/001'))->setRarity(new Rarity('SR')),
            new TcgCard()->setName('Sample Card B')->setCardNumber(new CardNumber('SAMPLE/002'))->setRarity(new Rarity('R')),
        ]);

        return $repository;
    }

    /**
     * @param list<array<string, float>|\Throwable> $script
     */
    private function tester(array $script, ?EmbeddedCardCatalogInterface $catalog = null, ?ScriptedReranker $ocr = null, ?CandidateRerankerInterface $llm = null): CommandTester
    {
        $catalog = $catalog instanceof EmbeddedCardCatalogInterface ? $catalog : new ArrayCardCatalog([
            'SAMPLE/001 SR' => true,
            'SAMPLE/002 R' => true,
        ]);
        $this->budget = new CountingRecognitionBudget();
        $this->matcher = new ScriptedCardMatcher($script, $this->budget);
        $command = new Command('app:recognition:evaluate');
        $command->setCode(new EvaluateRecognitionCommand(
            $this->budget,
            new ManifestReader($catalog, new PhotoInspector()),
            $catalog,
            new RecognitionEvaluator($this->matcher, new PhotoPreparer(), new MatchPolicy(), $this->cards()),
            new EvaluationStatistics(new MatchPolicy(), new RerankSettings()),
            new SummaryPrinter(),
            new ReportWriter(new CsvEncoder(), new Filesystem()),
            new EvaluationOptionsFactory(new ChainRerankerFactory(new RerankSettings(), new ServiceLocator(array_filter([
                'ocr' => $ocr instanceof ScriptedReranker ? static fn (): ScriptedReranker => $ocr : null,
                'llm' => $llm instanceof CandidateRerankerInterface ? static fn (): CandidateRerankerInterface => $llm : null,
            ])), new NullLogger()), new RerankSettings(), $this->projectDir),
        ));

        return new CommandTester($command);
    }

    /**
     * Answers for the photos in file name order a, b, c, d (a: card 1, b: card 2, c: card 2, d: card 1).
     *
     * @return list<array<string, float>>
     */
    private function script(): array
    {
        return [
            [
                'SAMPLE/001 SR' => 0.95,
                'SAMPLE/002 R' => 0.70,
            ],
            [
                'SAMPLE/002 R' => 0.91,
                'SAMPLE/001 SR' => 0.89,
            ],
            [
                'SAMPLE/001 SR' => 0.92,
                'SAMPLE/002 R' => 0.90,
            ],
            [
                'SAMPLE/002 R' => 0.60,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $options
     */
    private function execute(CommandTester $tester, array $input = [], array $options = [
        'interactive' => false,
    ]): int
    {
        return $tester->execute([
            'directory' => $this->directory,
        ] + $input, $options);
    }
}
