<?php

declare(strict_types=1);

namespace App\Import\TcgCard\Console;

use App\Shared\TcgCard\Document\TcgCard;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Query\Builder;
use MongoDB\BSON\Regex;
use Psr\Log\LoggerInterface;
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
    description: 'Create embeddings for the cards that do not have one yet',
)]
final class VectorizeCommand extends Command
{
    private const int DEFAULT_CHUNK_SIZE = 50;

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
            ->addOption('regex', mode: InputOption::VALUE_REQUIRED, description: 'Only vectorize cards whose findId matches this regular expression (case-insensitive, default: all)')
            ->addOption('chunk-size', mode: InputOption::VALUE_REQUIRED, description: 'Number of cards sent to the embedding API per request', default: self::DEFAULT_CHUNK_SIZE)
        ;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $verbosityLevelMap = [
            LogLevel::NOTICE => OutputInterface::VERBOSITY_NORMAL,
            LogLevel::INFO => OutputInterface::VERBOSITY_NORMAL,
        ];

        $chunkSize = filter_var($input->getOption('chunk-size'), FILTER_VALIDATE_INT);
        if (! \is_int($chunkSize) || $chunkSize < 1) {
            $output->writeln('<error>--chunk-size must be a positive integer.</error>');

            return Command::INVALID;
        }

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

        $failedChunks = $this->vectorizeInChunks($tcgCardsList, $chunkSize, $qb, $output, $logger);

        $logger->info('Document processing completed', [
            'failed_chunks' => $failedChunks,
        ]);
        $this->dm->flush();

        if ($failedChunks > 0) {
            $output->writeln(sprintf('<error>%d chunk(s) failed. Run the command again to retry the cards that are still without an embedding.</error>', $failedChunks));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<TcgCard> $cards
     * @param positive-int $chunkSize
     *
     * @return int the number of chunks that failed
     */
    private function vectorizeInChunks(array $cards, int $chunkSize, Builder $qb, OutputInterface $output, LoggerInterface $logger): int
    {
        $failedChunks = 0;
        $processed = 0;
        foreach (array_chunk($cards, $chunkSize) as $index => $chunk) {
            try {
                $this->vectorizeChunk($chunk, $qb);
                $processed += \count($chunk);
                $logger->info(sprintf('Vectorized %d of %d cards', $processed, \count($cards)));
            } catch (\Throwable $e) {
                ++$failedChunks;
                $output->writeln(sprintf(
                    '<error>Chunk %d (%d cards, starting with %s) failed: %s</error>',
                    $index + 1,
                    \count($chunk),
                    $chunk[0]->findId,
                    $e->getMessage(),
                ));
            }
        }

        return $failedChunks;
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
