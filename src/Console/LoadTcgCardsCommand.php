<?php

namespace App\Console;

use App\Service\TcgCardLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:load-tcg-cards',
    description: 'Load tcg cards from file',
)]
final class LoadTcgCardsCommand extends Command
{
    public function __construct(
        private readonly TcgCardLoader $tcgCardLoader,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $io->title('Loading artefacts from Below the Surface dataset');

        try {
            $count = 0;
            foreach ($this->tcgCardLoader->load() as $tcgCard) {
                $count++;
                if ($count % 100 === 0) {
                    $io->info("Loaded {$count} tcg cards...");
                }
            }

            $io->success("Successfully loaded {$count} tcg cards into the database.");

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error('Failed to load artefacts: ' . $e->getMessage());

            return Command::FAILURE;
        }
    }
}
