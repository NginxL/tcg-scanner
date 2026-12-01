<?php

declare(strict_types=1);

namespace App\Import\TcgCard\Console;

use App\Shared\TcgCard\Document\TcgCard;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Query\Builder;
use MongoDB\BSON\Regex;
use Psr\Log\LogLevel;
use Symfony\AI\Store\Document\VectorDocument;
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

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $verbosityLevelMap = [
            LogLevel::NOTICE => OutputInterface::VERBOSITY_NORMAL,
            LogLevel::INFO => OutputInterface::VERBOSITY_NORMAL,
        ];

        $qb = $this->dm->createQueryBuilder(TcgCard::class);

        $logger = new ConsoleLogger($output, $verbosityLevelMap);

        $regexOption = $input->getOption('regex');

        $tcgCards = $qb
            ->field('embeddingVector')
            ->equals(null)
            ->field('findId')
            ->equals(new Regex(\is_string($regexOption) ? $regexOption : '.*', 'i'))
            ->getQuery()
            ->execute()
        ;

        $chunkSize = 500;
        $counter = 0;
        /** @var list<TcgCard> $chunk */
        $chunk = [];

        /** @var list<TcgCard> $tcgCardsList */
        $tcgCardsList = [];
        if (\is_iterable($tcgCards)) {
            foreach ($tcgCards as $document) {
                \assert($document instanceof TcgCard);
                $tcgCardsList[] = $document;
            }
        }

        $logger->info('Starting vectorizer: ' . \count($tcgCardsList), [
            'total_documents' => \count($tcgCardsList),
        ]);

        foreach ($tcgCardsList as $document) {
            $chunk[] = $document;
            ++$counter;

            if ($chunkSize === \count($chunk)) {
                $logger->info("Processing chunk, at {$counter}", [
                    'processed_documents' => $counter,
                ]);
                $this->vectorizeChunk($chunk, $qb);

                $chunk = [];
            }
        }

        if ($chunk !== []) {
            $this->vectorizeChunk($chunk, $qb);
        }

        $logger->info('Document processing completed', [
            'total_documents' => $counter,
        ]);
        $this->dm->flush();

        return 0;
    }

    /**
     * @param list<TcgCard> $chunk
     */
    private function vectorizeChunk(array $chunk, Builder $qb): void
    {
        /** @var array<VectorDocument> $vectorDocuments */
        $vectorDocuments = $this->vectorizer->vectorize($chunk);

        foreach ($vectorDocuments as $document) {
            $qb->findAndUpdate()
                ->field('id')->equals($document->getId())
                ->field('embeddingVector')->set($document->getVector()->getData())
                ->getQuery()
                ->execute();
        }
    }
}
