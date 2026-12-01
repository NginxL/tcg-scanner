<?php

declare(strict_types=1);

namespace App\Import\MarketPrice\Console;

use App\Import\MarketPrice\Entity\TcgCardPriceLog;
use App\Shared\TcgCard\Entity\TcgCard;
use Doctrine\ORM\EntityManagerInterface;
use Money\Money;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCommand(
    name: 'app:import:yuyutei-prices',
    description: 'Scrape and update prices from yuyu-tei for JP TCG cards'
)]
class UpdateYuyuTeiPricesCommand extends Command
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('url', InputArgument::REQUIRED, 'The yuyu-tei.jp URL to scrape');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $urlArg = $input->getArgument('url');
        \assert(\is_string($urlArg));
        $url = $urlArg;

        $io->info(sprintf('Fetching data from "%s"...', $url));

        $response = $this->httpClient->request('GET', $url);

        if ($response->getStatusCode() !== 200) {
            $io->error('Failed to fetch data from the provided URL.');
            return Command::FAILURE;
        }

        $crawler = new Crawler($response->getContent());
        $io->text('Scraping blocks grouped by rarity from the page...');

        $pricesAdded = 0;

        // Find each block containing a rarity section
        $crawler->filter('div.cards-list')->each(function (Crawler $sectionNode) use (&$pricesAdded): void {
            try {
                $rarityText = $this->extractRarityText($sectionNode);
                if ($rarityText === null) {
                    return;
                }

                $sectionNode->filter('.card-product')->each(function (Crawler $node) use (&$pricesAdded, $rarityText): void {
                    $this->processCardProduct($node, $rarityText, $pricesAdded);
                });
            } catch (\Exception $e) {
                $this->logger->warning('Skipping section with parsing error', [
                    'exception' => $e->getMessage(),
                ]);
            }
        });

        if ($pricesAdded === 0) {
            $io->warning('No prices were mapped / saved. The structure of the page may have changed.');
        } else {
            $this->entityManager->flush();
            $io->success(sprintf('Successfully added %d prices to the log.', $pricesAdded));
        }

        return Command::SUCCESS;
    }

    private function extractRarityText(Crawler $sectionNode): ?string
    {
        $rarityHeaderNode = $sectionNode->filter('h3 span');
        if ($rarityHeaderNode->count() === 0) {
            return null;
        }

        $rarityText = trim($rarityHeaderNode->text());

        if ($rarityText === "\u{A0}") {
            return null;
        }

        return $rarityText;
    }

    private function processCardProduct(Crawler $node, string $rarityText, int &$pricesAdded): void
    {
        try {
            $idNode = $node->filter('span.d-block.border.border-dark');
            if ($idNode->count() === 0) {
                return;
            }

            $cardNumber = trim($idNode->text());

            $priceNode = $node->filter('strong.d-block.text-end');
            if ($priceNode->count() === 0) {
                return;
            }

            $priceText = $priceNode->text();
            $price = (int) preg_replace('/[^\d]/', '', $priceText);

            if ($price <= 0 || $cardNumber === '') {
                return;
            }

            $cards = $this->getJpCardsByCardNumberAndRarity($cardNumber, $rarityText);

            foreach ($cards as $card) {
                $priceLog = new TcgCardPriceLog();
                $priceLog->setTcgCard($card);
                $priceLog->setPrice(Money::JPY($price));

                $this->entityManager->persist($priceLog);
                $pricesAdded++;
            }
        } catch (\Exception $e) {
            $this->logger->warning('Skipping card with mapping error', [
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return list<TcgCard>
     */
    private function getJpCardsByCardNumberAndRarity(string $cardNumber, string $rarity): array
    {
        try {
            /** @var list<TcgCard> $exactMatches */
            $exactMatches = $this->entityManager->createQueryBuilder()
                ->select('c')
                ->from(TcgCard::class, 'c')
                ->andWhere('c.cardNumber = :exactNumber')
                ->andWhere('LOWER(c.rarity) = LOWER(:rarity)')
                ->setParameter('exactNumber', $cardNumber)
                ->setParameter('rarity', $rarity)
                ->getQuery()
                ->getResult();

            return $exactMatches;
        } catch (\Throwable $throwable) {
            $this->logger->error('Database query failed for card lookup', [
                'cardNumber' => $cardNumber,
                'rarity' => $rarity,
                'exception' => $throwable->getMessage(),
            ]);

            return [];
        }
    }
}
