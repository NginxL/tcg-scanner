<?php

namespace App\Import\TcgCard\Console;

use App\Shared\TcgCard\Document\TcgCard;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Query\Builder;
use MongoDB\BSON\Regex;
use Psr\Log\LogLevel;
use Symfony\AI\Store\Document\VectorizerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'ai:store:vectorize',
    description: 'Vectorize artefacts that do not have embeddings yet',
)]
final class VectorizeCommand extends Command
{
    public function __construct(
        private readonly DocumentManager $dm,
        #[Autowire(service: 'ai.vectorizer.voyage')]
        private readonly VectorizerInterface $vectorizer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('regex', mode: InputOption::VALUE_REQUIRED, description: 'Regex for findId of documents?')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $verbosityLevelMap = [
            LogLevel::NOTICE => OutputInterface::VERBOSITY_NORMAL,
            LogLevel::INFO   => OutputInterface::VERBOSITY_NORMAL,
        ];

        $qb = $this->dm->createQueryBuilder(TcgCard::class);

        $logger = new ConsoleLogger($output, $verbosityLevelMap);

        $tcgCards = $qb
            ->field('embeddingVector')
            ->equals(null)
            ->field('findId')
            ->equals(new Regex((string)$input->getOption('regex'), 'i'))
            ->getQuery()
            ->execute()
        ;

        $chunkSize = 500;
        $counter = 0;
        $chunk = [];

        $logger->info('Starting vectorizer: ' . count($tcgCards), ['total_documents' => count($tcgCards)]);

        foreach ($tcgCards as $document) {
            $chunk[] = $document;
            ++$counter;

            if ($chunkSize === \count($chunk)) {
                $logger->info("Processing chunk, at {$counter}", ['processed_documents' => $counter]);
                $this->vectorizeChunk($chunk, $qb);

                $chunk = [];
            }
        }

        if ([] !== $chunk) {
            $this->vectorizeChunk($chunk, $qb);
        }

        $logger->info('Document processing completed', ['total_documents' => $counter]);
        $this->dm->flush();

        return 0;
    }

    private function vectorizeChunk(array $chunk, Builder $qb): void
    {
        $vectorDocuments = $this->vectorizer->vectorize(
            $chunk,
            //['dimensions' => 512]
        );

        foreach ($vectorDocuments as $document) {
            $qb->findAndUpdate()
                ->field('id')->equals($document->getId())
                ->field('embeddingVector')->set($document->getVector()->getData())
                ->getQuery()
                ->execute();
        }
    }
}
