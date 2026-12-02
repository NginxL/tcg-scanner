<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Console;

use App\TcgCardMatching\Evaluation\CountingRecognitionBudget;
use App\TcgCardMatching\Evaluation\EmbeddedCardCatalogInterface;
use App\TcgCardMatching\Evaluation\Exception\ReportFailedException;
use App\TcgCardMatching\Evaluation\Manifest\Manifest;
use App\TcgCardMatching\Evaluation\Manifest\ManifestEntry;
use App\TcgCardMatching\Evaluation\Manifest\ManifestReader;
use App\TcgCardMatching\Evaluation\RecognitionEvaluator;
use App\TcgCardMatching\Evaluation\Report\ReportWriter;
use App\TcgCardMatching\Evaluation\Report\SummaryPrinter;
use App\TcgCardMatching\Evaluation\Statistics\EvaluationStatistics;
use App\TcgCardMatching\Evaluation\Statistics\PhotoOutcome;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:recognition:evaluate',
    description: 'Measure how often the scanner finds the right card in a folder of photos (paid Voyage calls, one per photo)',
    help: <<<'HELP'
        The folder holds the photos (JPEG, PNG or WebP) and a manifest.csv with the header <info>file,find_id</info>:
        the file name of each photo and the find id of the card on it (the key of the CSV export of the collection).

        Every photo is prepared the way the scan page does it (800 px wide JPEG), embedded by Voyage (<comment>one paid
        call per photo</comment>) and matched by the same matcher as /api/match, but the candidates are kept before the MATCH_MIN_SCORE cut and up to ten of them are asked for, whatever
        MATCH_MAX_CANDIDATES says for the web.
        The command prints the share of photos whose right card is the best candidate (top-1), among the best 5 and
        among the best <info>--top</info>, the scores of right and wrong cards, and what an auto-save score between 0.80
        and 0.98 would have done (with the web's MATCH_MIN_SCORE and MATCH_AUTO_SAVE_MARGIN).

        The calls do not count against VOYAGE_DAILY_LIMIT (that cap protects the web app); the command says how many it
        made. It asks before it starts, refuses more than <info>--max-calls</info> photos, and with <info>--no-interaction</info> it does
        not ask. <info>--dry-run</info> only checks the folder and the manifest and says how many calls a run would make.

        <info>--report=FILE.csv|FILE.json</info> writes one row per photo. The report contains find ids (card numbers) and stays
        on your disk; the command never sends it anywhere. Keep it out of anything you publish if your cards are private.

        Make a set of synthetic photos with <info>app:recognition:make-sample-set</info>; see docs/recognition-evaluation.md.
        HELP,
)]
final readonly class EvaluateRecognitionCommand
{
    /**
     * The evaluation asks the vector search for this many candidates, whatever MATCH_MAX_CANDIDATES says for the web.
     */
    private const int MAX_TOP = RecognitionEvaluator::CANDIDATES;

    public function __construct(
        private CountingRecognitionBudget $budget,
        private ManifestReader $manifestReader,
        private EmbeddedCardCatalogInterface $catalog,
        private RecognitionEvaluator $evaluator,
        private EvaluationStatistics $statistics,
        private SummaryPrinter $printer,
        private ReportWriter $reportWriter,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        InputInterface $input,
        #[Argument(description: 'Folder with the photos and manifest.csv')]
        string $directory,
        #[Option(description: 'Only the first N photos (in file name order)')]
        ?int $limit = null,
        #[Option(description: 'Also report the share of photos whose right card is among the best K candidates (1 to 10)')]
        int $top = 5,
        #[Option(description: 'Write one row per photo to this file (.csv or .json); it holds card keys and stays on your disk')]
        ?string $report = null,
        #[Option(description: 'Refuse to make more paid calls than this', name: 'max-calls')]
        int $maxCalls = 300,
        #[Option(description: 'Check the folder and the manifest, make no call', name: 'dry-run')]
        bool $dryRun = false,
    ): int {
        $problem = $this->optionProblem($limit, $top, $maxCalls, $report) ?? $this->indexProblem();
        if ($problem !== null) {
            $io->error($problem);

            return Command::INVALID;
        }
        $manifest = $this->manifestReader->read($directory);
        if (! $manifest->isValid()) {
            return $this->reportManifestProblems($io, $manifest);
        }
        $entries = $manifest->sorted($limit);
        if (! $this->mayStart($io, $input, \count($entries), $maxCalls, $dryRun)) {
            return $dryRun ? Command::SUCCESS : Command::FAILURE;
        }

        return $this->run($io, $directory, $entries, $top, $report);
    }

    private function optionProblem(?int $limit, int $top, int $maxCalls, ?string $report): ?string
    {
        return match (true) {
            $limit !== null && $limit < 1 => '--limit must be a positive number.',
            $top < 1 || $top > self::MAX_TOP => \sprintf('--top must be between 1 and %d (the evaluation asks the matcher for %d candidates).', self::MAX_TOP, self::MAX_TOP),
            $maxCalls < 1 => '--max-calls must be a positive number.',
            $report !== null && ! ReportWriter::supports($report) => '--report must end in .csv or .json.',
            default => null,
        };
    }

    private function indexProblem(): ?string
    {
        if ($this->catalog->countEmbedded() === 0) {
            return 'No card has an embedding, so nothing can be found. Import the cards and run "php bin/console ai:store:vectorize" first.';
        }

        return $this->catalog->isSearchIndexQueryable() ? null : 'The vector search index "default" is not ready yet (MongoDB builds it after the first import). Wait a minute and try again, or run "make sf-mongo-indexes".';
    }

    private function reportManifestProblems(SymfonyStyle $io, Manifest $manifest): int
    {
        $io->error('The photo folder cannot be used; nothing was sent to Voyage.');
        $io->listing(\array_slice($manifest->problems, 0, 50));
        if (\count($manifest->problems) > 50) {
            $io->writeln(\sprintf('... and %d more problems.', \count($manifest->problems) - 50));
        }
        if ($manifest->entries === [] && $manifest->problems === []) {
            $io->writeln('The manifest has no rows.');
        }

        return Command::INVALID;
    }

    /**
     * Prints the cost and decides whether the run may start: too many calls refuse it, a person is asked, a run with
     * --no-interaction goes on.
     */
    private function mayStart(SymfonyStyle $io, InputInterface $input, int $calls, int $maxCalls, bool $dryRun): bool
    {
        $io->writeln(\sprintf('This run makes <comment>%d paid Voyage embedding calls</comment> (one per photo). They are not counted against VOYAGE_DAILY_LIMIT.', $calls));
        if ($dryRun) {
            $io->success('The folder and the manifest are fine. Dry run, no call was made.');

            return false;
        }
        if ($calls > $maxCalls) {
            $io->error(\sprintf('Refusing %d calls, more than --max-calls=%d. Use --limit, or raise --max-calls if you mean it.', $calls, $maxCalls));

            return false;
        }
        if (! $input->isInteractive()) {
            return true;
        }
        return $io->confirm(\sprintf('Make %d paid calls now?', $calls), false);
    }

    /**
     * @param list<ManifestEntry> $entries
     */
    private function run(SymfonyStyle $io, string $directory, array $entries, int $top, ?string $report): int
    {
        $progress = $io->createProgressBar(\count($entries));
        $outcomes = $this->evaluator->evaluate($directory, $entries, static function () use ($progress): void {
            $progress->advance();
        });
        $progress->finish();
        $io->newLine(2);

        $this->printOutcome($io, $outcomes, \count($entries), $top);
        $io->writeln(\sprintf('Paid Voyage calls made: <info>%d</info> (not counted against VOYAGE_DAILY_LIMIT).', $this->budget->calls()));

        return $this->writeReport($io, $outcomes, $report) && \count($outcomes) === \count($entries) ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * The K of the hit rates: always 1 and 5, and the one asked for with --top.
     *
     * @return list<int>
     */
    private function ks(int $top): array
    {
        $ks = array_unique([1, 5, $top]);
        sort($ks);

        return $ks;
    }

    /**
     * @param list<PhotoOutcome> $outcomes
     */
    private function printOutcome(SymfonyStyle $io, array $outcomes, int $asked, int $top): void
    {
        $this->printer->print($io, $this->statistics->summarise($outcomes, $this->ks($top)));
        if (\count($outcomes) < $asked) {
            $io->warning(\sprintf('Stopped after %d of %d photos: %d in a row failed, the recognition service looks unavailable.', \count($outcomes), $asked, RecognitionEvaluator::MAX_CONSECUTIVE_FAILURES));
        }
        foreach (array_filter($outcomes, static fn (PhotoOutcome $o): bool => $o->failed()) as $failed) {
            $io->writeln(\sprintf('<error>%s</error>: %s', $failed->file, (string) $failed->error));
        }
        if ($outcomes !== [] && array_all($outcomes, static fn (PhotoOutcome $o): bool => $o->candidates === [] && ! $o->failed())) {
            $io->warning('No photo returned any candidate. The vector search index is probably not ready or the cards have no embedding.');
        }
    }

    /**
     * @param list<PhotoOutcome> $outcomes
     */
    private function writeReport(SymfonyStyle $io, array $outcomes, ?string $report): bool
    {
        if ($report === null) {
            return true;
        }
        try {
            $this->reportWriter->write($report, $outcomes);
        } catch (ReportFailedException $e) {
            $io->error($e->getMessage());

            return false;
        }
        $io->writeln(\sprintf('Report written to %s (one row per photo; it contains card keys and stays on your disk).', $report));

        return true;
    }
}
