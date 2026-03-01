<?php

namespace App\Import\TcgCard\Loader;

use App\Document\Artefact;
use App\Document\YearRange;
use App\Shared\TcgCard\Document\TcgCard;
use App\Shared\TcgCard\Repository\TcgCardRepository;
use App\Shared\TcgCard\Repository\TcgGameRepository;
use App\Shared\TcgCard\Repository\TcgSetRepository;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Store\Document\LoaderInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class TcgCardWeissSchwarzLoader implements LoaderInterface
{
    private const DATA_SET_URL = __DIR__ . '/../../files/SFN_S108.json';

    private readonly HttpClientInterface $httpClient;
    public function __construct(
        private readonly DocumentManager $dm,
        private readonly EntityManagerInterface $entityManager,
        private readonly TcgGameRepository $tcgGameRepository,
        private readonly TcgSetRepository $tcgSetRepository,
        private readonly TcgCardRepository $tcgCardRepository,
    )
    {
        $this->httpClient = HttpClient::create();
    }

    /**
     * @throws TransportExceptionInterface
     */
    public function load(?string $source = null, array $options = []): iterable
    {
        $schemaManager = $this->dm->getSchemaManager();
        $schemaManager->ensureIndexes();
        $schemaManager->createSearchIndexes();

        foreach ($this->loadDataSet($source ?? self::DATA_SET_URL) as $row) {
            $tcgGame = $this->tcgGameRepository->createOrGet('Weiss Schwarz', $options['language'], 'https://ws-tcg.com/wordpress/wp-content/themes/ws-tcg/img/logo-ws.png');
            $tcgSet = $this->tcgSetRepository->createOrGet($tcgGame, $row['expansion'], $row['set']);

            if (!isset($row['rarity'])) {
                continue;
            }

            $tcgCard = (new \App\Shared\TcgCard\Entity\TcgCard())
                ->setName($row['name'])
                ->setCardNumber($row['code'])
                ->setRarity($row['rarity'])
                ->setImage($row['image'])
                ->setSourceData($row);

            $tcgCard->setFindId($tcgCard->getFindId());

            $existingTcgCard = $this->tcgCardRepository->findOneBy(['cardNumber' => $tcgCard->getCardNumber(), 'rarity' => $tcgCard->getRarity()]);

            if(!$existingTcgCard instanceof \App\Shared\TcgCard\Entity\TcgCard) {
                $this->tcgCardRepository->create($tcgCard);
                if (!$tcgSet->hasCardWithFindId($tcgCard)) {
                    $tcgSet->addCard($tcgCard);
                    $this->entityManager->flush();
                }
            }

            if ($tcgSet->getPreviewImage() === null) { // set image of the first card as a preview image for the set
                $tcgSet->setPreviewImage($tcgCard->getImage());
            }

            $summary = implode('. ', array_filter(array_map(function ($key) use ($row) {
                return $row[$key] ?? '';
            }, ['name', 'code', 'rarity'])));

            $findId = $tcgCard->getFindId();

            $tcgCardDocument = new TcgCard(
                findId: $findId,
                summary: $summary,
                imageUrls: [$row['image']]
            );

            if (!$this->dm->getRepository(TcgCard::class)->findOneBy(['findId' => $tcgCardDocument->findId]) instanceof TcgCard) {
                $this->dm->persist($tcgCardDocument);
            }

            unset($tcgCard, $existingTcgCard, $tcgSet, $tcgGame);
            yield $tcgCardDocument;
        }
        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->dm->flush();
        $this->dm->clear();
    }

    private function loadDataSet(string $source): iterable
    {
        $data = json_decode(file_get_contents($source), true);

        if ($data === null) {
            throw new \RuntimeException('Failed to load data from source: ' . $source);
        }

        foreach ($data as $row) {
            yield $row;
        }

        unset($data);
    }
}
