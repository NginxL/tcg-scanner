<?php

declare(strict_types=1);

namespace App\Demo\Console;

use App\Demo\DemoAccount;
use App\Demo\DemoCatalog;
use App\Demo\DemoSeeder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\When;

#[AsCommand(
    name: 'app:demo:seed',
    description: 'Load the invented sample cards and the demo user (demo environment only, idempotent)',
)]
#[When(DemoCatalog::ENVIRONMENT)]
final readonly class DemoSeedCommand
{
    public function __construct(
        private DemoSeeder $seeder,
        private DemoCatalog $catalog,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Seconds to wait until the vector search index returns every sample card')]
        int $timeout = 120,
    ): int {
        $this->seeder->seed();
        $io->writeln(\sprintf('Loaded %d sample cards of "%s" and the demo user. Waiting for the vector search index...', \count($this->catalog->cards()), $this->catalog->gameName));

        $found = $this->seeder->waitUntilSearchable($timeout);

        $io->success(\sprintf('%d sample cards are searchable. Login: %s / %s', $found, DemoAccount::EMAIL, DemoAccount::PASSWORD));

        return Command::SUCCESS;
    }
}
