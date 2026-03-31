<?php

declare(strict_types=1);

namespace App\Import\TcgCard\Console;

use App\Import\TcgCard\Loader\CardLoaderInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

#[AsCommand(
    name: 'app:load-tcg-cards',
    description: 'Load tcg cards from file',
)]
final class LoadTcgCardsCommand extends Command
{
    public function __construct(
        private readonly CardLoaderInterface $tcgCardLoader,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('root', mode: InputOption::VALUE_REQUIRED, description: 'Root directory for json files to import')
            ->addOption('language', mode: InputOption::VALUE_REQUIRED, description: 'Language of the files to import')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Loading tcg cards');

        $resolvedDirectory = $this->resolveDirectory($input);

        if ($resolvedDirectory === null) {
            $io->error('Invalid root directory.');
            return Command::FAILURE;
        }

        $io->info('Executing for files in ' . $resolvedDirectory);
        $language = \is_string($input->getOption('language')) ? $input->getOption('language') : '';

        try {
            $this->importFiles($resolvedDirectory, $language, $io);
            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error('Failed to load tcg cards: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }

    private function resolveDirectory(InputInterface $input): ?string
    {
        $directory = $input->getOption('root');
        $resolved = \is_string($directory) ? realpath($directory) : false;

        return $resolved !== false ? $resolved : null;
    }

    private function importFiles(string $directory, string $language, SymfonyStyle $io): void
    {
        $finder = (new Finder())->files()->name('*.json')->in($directory);

        foreach ($finder as $file) {
            $count = $this->importFile($file, $language);
            $io->success("Successfully loaded {$count} tcg cards from {$file->getFilename()}.");
        }
    }

    private function importFile(SplFileInfo $file, string $language): int
    {
        $realPath = $file->getRealPath();
        if ($realPath === false) {
            return 0;
        }

        $count = 0;
        foreach ($this->tcgCardLoader->load($realPath, [
            'language' => $language,
        ]) as $tcgCard) {
            $count++;
        }

        return $count;
    }
}
