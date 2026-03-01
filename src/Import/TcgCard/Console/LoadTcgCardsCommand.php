<?php

namespace App\Import\TcgCard\Console;

use App\Import\TcgCard\Loader\TcgCardWeissSchwarzLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Finder\Finder;

#[AsCommand(
    name: 'app:load-tcg-cards',
    description: 'Load tcg cards from file',
)]
final class LoadTcgCardsCommand extends Command
{
    public function __construct(
        private readonly TcgCardWeissSchwarzLoader $tcgCardLoader,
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

        $directory = $input->getOption('root');

        if ($directory === null || realpath($directory) === false) {
            $io->error("Invalid root directory: {$directory}");
            return Command::FAILURE;
        }

        $io->info('Executing for files in ' . realpath($directory));

        $finder = new Finder();

        try {
            foreach ($finder->files()->name('*.json')->in($input->getOption('root')) as $file) {
                $count = 0;
                foreach ($this->tcgCardLoader->load($file->getRealPath(), ['language' => $input->getOption('language')]) as $tcgCard) {
                    $count++;
                    if ($count % 100 === 0) {
                        $io->info("Loaded {$count} tcg cards from {$file->getFilename()}...");
                    }
                }

                $io->success("Successfully loaded {$count} tcg cards into the database.");
            }

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error('Failed to load tcg cards: ' . $e->getMessage());

            return Command::FAILURE;
        }
    }
}
