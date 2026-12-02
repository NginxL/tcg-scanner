<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Console;

use App\TcgCardMatching\Evaluation\Exception\SampleSetException;
use App\TcgCardMatching\Evaluation\SampleSet\Difficulty;
use App\TcgCardMatching\Evaluation\SampleSet\SampleSetBuilder;
use App\TcgCardMatching\Evaluation\SampleSet\SampleSetOptions;
use App\TcgCardMatching\Evaluation\SampleSet\SampleSetResult;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:recognition:make-sample-set',
    description: 'Make a synthetic photo set (card pictures drawn as phone photos) for app:recognition:evaluate',
    help: <<<'HELP'
        Picks random cards that have an embedding, downloads the first picture of each (https only, size and time limits),
        draws one or more "phone photos" of it (smaller card on a background, a few degrees of rotation, a perspective
        tilt, brightness, contrast and colour shift, a slight blur, sometimes a glare spot, JPEG compression) and writes
        the photos and a manifest.csv into the folder (default: var/recognition-sample-set, which Git ignores).

        <comment>The result is optimistic.</comment> The pictures that are photographed here are the pictures that were embedded,
        so the scanner has seen every card before. Real photos taken with a phone are the reference; use this set for
        a first number and to compare settings. The set only goes to your disk. Do not commit it or publish it, the card
        pictures belong to their owners.

        <info>--seed</info> repeats the choice of the cards and every distortion; without it a seed is drawn and printed.
        The command makes no paid call, only the downloads of the card pictures.
        HELP,
)]
final readonly class MakeSampleSetCommand
{
    private const int MAX_COUNT = 2000;

    private const int MAX_VARIANTS = 10;

    public function __construct(
        private SampleSetBuilder $builder,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Folder for the photos and manifest.csv (created if it does not exist)')]
        string $directory = 'var/recognition-sample-set',
        #[Option(description: 'Number of cards (1 to 2000)')]
        int $count = 200,
        #[Option(description: 'Photos per card (1 to 10)')]
        int $variants = 1,
        #[Option(description: 'How bad the photos are: easy, medium or hard')]
        string $difficulty = 'medium',
        #[Option(description: 'Seed for a repeatable set (default: random, printed)')]
        ?int $seed = null,
        #[Option(description: 'Only cards of the game with this name')]
        ?string $game = null,
        #[Option(description: 'Replace the manifest.csv of an existing set in the folder')]
        bool $force = false,
    ): int {
        $level = Difficulty::tryFrom($difficulty);
        if ($level === null || $count < 1 || $count > self::MAX_COUNT || $variants < 1 || $variants > self::MAX_VARIANTS) {
            $io->error(\sprintf('Check the options: --difficulty is easy, medium or hard; --count is 1 to %d; --variants is 1 to %d.', self::MAX_COUNT, self::MAX_VARIANTS));

            return Command::INVALID;
        }
        $seed ??= random_int(1, 2_000_000_000);
        $io->writeln(\sprintf('Building %d photos of %d cards (difficulty %s, seed %d) in %s ...', $count * $variants, $count, $level->value, $seed, $directory));

        try {
            $result = $this->builder->build($directory, new SampleSetOptions($count, $variants, $seed, $level, $game, $force), $this->progress($io));
        } catch (SampleSetException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $this->summarise($io, $result, $count, $directory, $seed);

        return Command::SUCCESS;
    }

    /**
     * @return \Closure(string, bool): void
     */
    private function progress(SymfonyStyle $io): \Closure
    {
        return static function (string $findId, bool $worked) use ($io): void {
            $io->writeln(\sprintf('%s %s', $worked ? '<info>ok</info>  ' : '<error>skip</error>', $findId), SymfonyStyle::VERBOSITY_VERBOSE);
        };
    }

    private function summarise(SymfonyStyle $io, SampleSetResult $result, int $count, string $directory, int $seed): void
    {
        foreach ($result->failures as $failure) {
            $io->writeln(\sprintf('<comment>skipped</comment> %s: %s', $failure->findId, $failure->reason));
        }
        if ($result->cards < $count) {
            $io->warning(\sprintf('Only %d of %d cards could be used (%d skipped).', $result->cards, $count, \count($result->failures)));
        }
        $io->success(\sprintf('%d photos of %d cards written to %s (seed %d). Evaluate them with: php bin/console app:recognition:evaluate %s', $result->photos, $result->cards, $directory, $seed, $directory));
    }
}
