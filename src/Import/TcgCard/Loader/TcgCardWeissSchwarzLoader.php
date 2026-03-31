<?php

declare(strict_types=1);

namespace App\Import\TcgCard\Loader;

use App\Import\Exception\ImportFailedException;
use App\Import\Exception\InvalidCardDataException;
use App\Shared\TcgCard\Document\TcgCard;
use App\Shared\TcgCard\Repository\TcgCardRepositoryInterface;
use App\Shared\TcgCard\Repository\TcgGameRepository;
use App\Shared\TcgCard\Repository\TcgSetRepository;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Store\Document\LoaderInterface;

final readonly class TcgCardWeissSchwarzLoader implements LoaderInterface, CardLoaderInterface
{
    private const string DATA_SET_URL = __DIR__ . '/../../files/SFN_S108.json';

    public function __construct(
        private DocumentManager $dm,
        private EntityManagerInterface $entityManager,
        private TcgGameRepository $tcgGameRepository,
        private TcgSetRepository $tcgSetRepository,
        private TcgCardRepositoryInterface $tcgCardRepository,
    ) {
    }

    public function supports(string $format): bool
    {
        return $format === 'weiss-schwarz';
    }

    public function load(?string $source = null, array $options = []): iterable // @phpstan-ignore shipmonk.returnListNotUsed (Interface requires iterable return type)
    {
        $schemaManager = $this->dm->getSchemaManager();
        $schemaManager->ensureIndexes();
        $schemaManager->createSearchIndexes();

        $dataSet = $this->loadDataSet($source ?? self::DATA_SET_URL);
        $documents = $this->processDataSet($dataSet, $options);

        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->dm->flush();
        $this->dm->clear();

        return $documents;
    }

    /**
     * @param list<array<string, mixed>> $dataSet
     * @param array<string, mixed> $options
     * @return list<TcgCard>
     */
    private function processDataSet(array $dataSet, array $options): array
    {
        $documents = [];
        foreach ($dataSet as $row) {
            $document = $this->processRow($row, $options);
            if ($document instanceof \App\Shared\TcgCard\Document\TcgCard) {
                $documents[] = $document;
            }
        }

        return $documents;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $options
     */
    private function processRow(array $row, array $options): ?TcgCard
    {
        if (! isset($row['rarity']) || ! \is_string($row['rarity'])) {
            return null;
        }

        $language = $this->extractString($options, 'language');
        $tcgGame = $this->tcgGameRepository->createOrGet('Weiss Schwarz', $language, 'https://ws-tcg.com/wordpress/wp-content/themes/ws-tcg/img/logo-ws.png');
        $tcgSet = $this->tcgSetRepository->createOrGet($tcgGame, $this->extractString($row, 'expansion'), $this->extractString($row, 'set'));

        $name = $this->extractString($row, 'name');
        $code = $this->extractString($row, 'code');
        $image = $this->extractString($row, 'image');

        $tcgCard = $this->createEntityCard($name, $code, $row['rarity'], $image, $row);
        $this->persistEntityIfNew($tcgCard, $tcgSet);

        if ($tcgSet->getPreviewImage() === null) {
            $tcgSet->setPreviewImage($tcgCard->getImage() ?? '');
        }

        return $this->createDocumentCard($tcgCard, $name, $code, $row['rarity'], $image);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function extractString(array $data, string $key): string
    {
        return isset($data[$key]) && \is_string($data[$key]) ? $data[$key] : '';
    }

    /**
     * @param array<string, mixed> $sourceData
     */
    private function createEntityCard(string $name, string $code, string $rarity, string $image, array $sourceData): \App\Shared\TcgCard\Entity\TcgCard
    {
        $tcgCard = (new \App\Shared\TcgCard\Entity\TcgCard())
            ->setName($name)
            ->setCardNumber($code)
            ->setRarity($rarity)
            ->setImage($image)
            ->setSourceData($sourceData);

        $tcgCard->setFindId($tcgCard->getFindId());

        return $tcgCard;
    }

    private function persistEntityIfNew(\App\Shared\TcgCard\Entity\TcgCard $tcgCard, \App\Shared\TcgCard\Entity\TcgSet $tcgSet): void
    {
        $existing = $this->tcgCardRepository->findOneBy([
            'cardNumber' => $tcgCard->getCardNumber(),
            'rarity' => $tcgCard->getRarity(),
        ]);

        if (! $existing instanceof \App\Shared\TcgCard\Entity\TcgCard) {
            $this->tcgCardRepository->create($tcgCard);
            if (! $tcgSet->hasCardWithFindId($tcgCard)) {
                $tcgSet->addCard($tcgCard);
                $this->entityManager->flush();
            }
        }
    }

    private function createDocumentCard(\App\Shared\TcgCard\Entity\TcgCard $tcgCard, string $name, string $code, string $rarity, string $image): TcgCard
    {
        $summary = implode('. ', array_filter([$name, $code, $rarity], static fn (string $v): bool => $v !== ''));
        $findId = $tcgCard->getFindId() ?? $code . ' ' . $rarity;

        $tcgCardDocument = new TcgCard(
            findId: $findId,
            summary: $summary,
            imageUrls: [$image]
        );

        if (! $this->dm->getRepository(TcgCard::class)->findOneBy([
            'findId' => $tcgCardDocument->findId,
        ]) instanceof TcgCard) {
            $this->dm->persist($tcgCardDocument);
        }

        return $tcgCardDocument;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadDataSet(string $source): array
    {
        $contents = file_get_contents($source);
        if ($contents === false) {
            throw new ImportFailedException('Failed to read file: ' . $source);
        }

        $data = json_decode($contents, true);

        if (! \is_array($data)) {
            throw new InvalidCardDataException('Failed to load data from source: ' . $source);
        }

        /** @var list<array<string, mixed>> $data */
        return $data;
    }
}
