<?php

declare(strict_types=1);

namespace App\Import\Console;

use Doctrine\ODM\MongoDB\DocumentManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:mongo:ensure-indexes',
    description: 'Ensure MongoDB indexes and vector search indexes are created',
)]
final class EnsureMongoIndexesCommand extends Command
{
    public function __construct(
        private readonly DocumentManager $dm
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $schemaManager = $this->dm->getSchemaManager();
        $schemaManager->ensureIndexes();
        $schemaManager->createSearchIndexes();

        $output->writeln('<info>MongoDB indexes ensured successfully.</info>');

        return Command::SUCCESS;
    }
}
