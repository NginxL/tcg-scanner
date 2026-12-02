<?php

declare(strict_types=1);

namespace App\Tests\TcgCardMatching\Console;

use App\TcgCardMatching\Console\MakeSampleSetCommand;
use App\TcgCardMatching\Evaluation\SampleSet\BackgroundPainter;
use App\TcgCardMatching\Evaluation\SampleSet\CardImageDownloader;
use App\TcgCardMatching\Evaluation\SampleSet\CardPhotoSimulator;
use App\TcgCardMatching\Evaluation\SampleSet\Difficulty;
use App\TcgCardMatching\Evaluation\SampleSet\GlarePainter;
use App\TcgCardMatching\Evaluation\SampleSet\SampleManifestWriter;
use App\TcgCardMatching\Evaluation\SampleSet\SampleSetBuilder;
use App\TcgCardMatching\Evaluation\SampleSet\SampleSetOptions;
use App\TcgCardMatching\Evaluation\SampleSet\SampleSetResult;
use App\Tests\Stub\ArrayCardCatalog;
use App\Tests\Support\TestImages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Encoder\CsvEncoder;

#[CoversClass(MakeSampleSetCommand::class)]
#[UsesClass(SampleSetBuilder::class)]
#[UsesClass(SampleSetOptions::class)]
#[UsesClass(SampleSetResult::class)]
#[UsesClass(SampleManifestWriter::class)]
#[UsesClass(CardImageDownloader::class)]
#[UsesClass(CardPhotoSimulator::class)]
#[UsesClass(BackgroundPainter::class)]
#[UsesClass(GlarePainter::class)]
#[UsesClass(Difficulty::class)]
final class MakeSampleSetCommandTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/make-sample-set-test-' . bin2hex(random_bytes(6));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testBuildsTheSetAndPrintsTheSeedAndTheEvaluationCommand(): void
    {
        $tester = $this->tester();

        $status = $tester->execute([
            'directory' => $this->directory,
            '--count' => '2',
            '--variants' => '2',
            '--difficulty' => 'easy',
            '--seed' => '77',
        ]);

        self::assertSame(Command::SUCCESS, $status);
        $display = $this->flat($tester);
        self::assertStringContainsString('4 photos of 2 cards written to ' . $this->directory . ' (seed 77)', $display);
        self::assertStringContainsString('app:recognition:evaluate ' . $this->directory, $display);
        self::assertFileExists($this->directory . '/manifest.csv');
    }

    public function testDrawsAndPrintsASeedWhenNoneIsGiven(): void
    {
        $tester = $this->tester();

        $tester->execute([
            'directory' => $this->directory,
            '--count' => '1',
        ]);

        self::assertMatchesRegularExpression('/seed \d+\)/', $tester->getDisplay());
        self::assertStringContainsString('difficulty medium', $tester->getDisplay());
    }

    public function testReportsSkippedCardsAndWarnsAboutAShortSet(): void
    {
        $tester = $this->tester();

        $status = $tester->execute([
            'directory' => $this->directory,
            '--count' => '3',
            '--seed' => '1',
        ]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('skipped SAMPLE/003 SR: the card has no image URL.', $this->flat($tester));
        self::assertStringContainsString('Only 2 of 3 cards could be used (1 skipped).', $this->flat($tester));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function badOptions(): iterable
    {
        yield 'difficulty' => [[
            '--difficulty' => 'extreme',
        ]];
        yield 'count zero' => [[
            '--count' => '0',
        ]];
        yield 'count too large' => [[
            '--count' => '2001',
        ]];
        yield 'variants zero' => [[
            '--variants' => '0',
        ]];
        yield 'variants too many' => [[
            '--variants' => '11',
        ]];
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('badOptions')]
    public function testRefusesBadOptions(array $options): void
    {
        $tester = $this->tester();

        $status = $tester->execute([
            'directory' => $this->directory,
        ] + $options);

        self::assertSame(Command::INVALID, $status);
        self::assertStringContainsString('Check the options', $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->directory);
    }

    public function testFailsWithAMessageWhenTheFolderAlreadyHoldsASet(): void
    {
        $tester = $this->tester();
        $tester->execute([
            'directory' => $this->directory,
            '--count' => '1',
            '--seed' => '1',
        ]);

        $status = $tester->execute([
            'directory' => $this->directory,
            '--count' => '1',
            '--seed' => '2',
        ]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('already exists; use --force', $this->flat($tester));

        self::assertSame(Command::SUCCESS, $tester->execute([
            'directory' => $this->directory,
            '--count' => '1',
            '--seed' => '2',
            '--force' => true,
        ]));
    }

    private function tester(): CommandTester
    {
        $filesystem = new Filesystem();
        $builder = new SampleSetBuilder(
            new ArrayCardCatalog(
                [
                    'SAMPLE/001 SR' => true,
                    'SAMPLE/002 SR' => true,
                    'SAMPLE/003 SR' => true,
                ],
                [
                    'SAMPLE/001 SR' => 'https://images.example.com/1.png',
                    'SAMPLE/002 SR' => 'https://images.example.com/2.png',
                ],
            ),
            new CardImageDownloader(new MockHttpClient(static fn (): MockResponse => new MockResponse(TestImages::png(500, 700)))),
            new CardPhotoSimulator(new BackgroundPainter(), new GlarePainter()),
            new SampleManifestWriter(new CsvEncoder(), $filesystem),
            $filesystem,
        );
        $command = new Command('app:recognition:make-sample-set');
        $command->setCode(new MakeSampleSetCommand($builder));

        return new CommandTester($command);
    }

    /**
     * The display with the line breaks of the console blocks taken out.
     */
    private function flat(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
