<?php

declare(strict_types=1);

namespace App\Import\MarketPrice\Console;

use App\Import\MarketPrice\Entity\TcgCardPriceLog;
use App\Shared\TcgCard\Entity\TcgCard;
use App\Shared\TcgCard\Entity\TcgSet;
use Doctrine\ORM\EntityManagerInterface;
use Money\Money;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DomCrawler\Crawler;
use Psr\Log\LoggerInterface;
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

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $url = $input->getArgument('url');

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
        $crawler->filter('div.cards-list')->each(function (Crawler $sectionNode) use (&$pricesAdded, $io) {
            try {
                // Determine the Rarity from the Header. Example:
                // <h3 ...><span ...>SSP</span> Card List</h3>
                $rarityHeaderNode = $sectionNode->filter('h3 span');
                if ($rarityHeaderNode->count() === 0) {
                    return; // No Rarity found, skip this block
                }

                $rarityText = trim($rarityHeaderNode->text());

                if ($rarityText === "\u{A0}") {
                    return;
                }

                // Find all individual product cards within this list block
                $sectionNode->filter('.card-product')->each(function (Crawler $node) use (&$pricesAdded, $rarityText) {
                    try {
                        // Gather ID string (e.g. "UMA/W134-056SSP")
                        $idNode = $node->filter('span.d-block.border.border-dark');
                        if ($idNode->count() === 0) {
                            return;
                        }

                        $cardNumber = trim($idNode->text());

                        // Gather price
                        $priceNode = $node->filter('strong.d-block.text-end');
                        if ($priceNode->count() === 0) {
                            return;
                        }

                        $priceText = $priceNode->text();

                        // Strip non-digits (e.g. "29,800 円" becomes 29800)
                        $price = (int) preg_replace('/[^\d]/', '', $priceText);

                        if ($price <= 0 || empty($cardNumber)) {
                            return;
                        }

                        // Fetch the matching cards from the database using our smart fallback
                        $cards = $this->getJpCardsByCardNumberAndRarity($cardNumber, $rarityText);

                        if (!empty($cards)) {
                            foreach ($cards as $card) {
                                $priceLog = new TcgCardPriceLog();
                                $priceLog->setTcgCard($card);
                                $priceLog->setPrice(Money::JPY($price));

                                $this->entityManager->persist($priceLog);
                                $pricesAdded++;
                            }
                        }
                    } catch (\Exception $e) {
                        $this->logger->warning('Skipping card with mapping error', ['exception' => $e->getMessage()]);
                    }
                });
            } catch (\Exception $e) {
                $this->logger->warning('Skipping section with parsing error', ['exception' => $e->getMessage()]);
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

    /**
     * @return TcgCard[] Map of card numbers to arrays of TcgCards matches by exact rarity.
     */
    private function getJpCardsByCardNumberAndRarity(string $cardNumber, string $rarity): array
    {
        // Fallback Strategy: Strip trailing uppercase/lowercase letters to get true numeric base
        // e.g., UMA/W134-056SSP -> UMA/W134-056
        // e.g., UMA/W134-034R -> UMA/W134-034
        // (Does not affect UMA/W134-P07 because '07' is at the end)
        //$baseNumber = preg_replace('/[a-zA-Z]+$/', '', $cardNumber);

        // First, attempt to match the completely exact string (e.g. "UMA/W134-P07" or raw basic formats)
        $exactMatches = [];
        try {
            $exactMatches = $this->entityManager->createQueryBuilder()
                ->select('c')
                ->from(TcgCard::class, 'c')
                ->andWhere('c.cardNumber = :exactNumber')
                ->andWhere('LOWER(c.rarity) = LOWER(:rarity)')
                ->setParameter('exactNumber', $cardNumber) // Note: using the raw $cardNumber here!
                ->setParameter('rarity', $rarity)
                ->getQuery()
                ->getResult();
        } catch (\Throwable $throwable) {
            $this->logger->error('Database query failed for card lookup', [
                'cardNumber' => $cardNumber,
                'rarity' => $rarity,
                'exception' => $throwable->getMessage(),
            ]);

            return [];
        }

        return $exactMatches;
    }
}
