<?php

namespace App\Service;

use App\Document\Artefact;
use App\Document\TcgCard;
use App\Document\YearRange;
use Doctrine\ODM\MongoDB\DocumentManager;
use Symfony\AI\Store\Document\LoaderInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class TcgCardLoader implements LoaderInterface
{
    private const DATA_SET_URL = __DIR__ . '/../../files/SFN_S108.json';

    private readonly HttpClientInterface $httpClient;
    public function __construct(private readonly DocumentManager $dm)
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
            $summary = implode('. ', array_filter(array_map(function ($key) use ($row) {
                return $row[$key] ?? '';
            }, ['name', 'code', 'rarity'])));
            $findId = $row['code'].' '.$row['rarity'];
            $tcgCard = new TcgCard(
                findId: $row['code'].' '.$row['rarity'],
                summary: $summary,
                imageUrls: [$row['image']]
            );

            $this->dm->persist($tcgCard);
            echo "Persisted tcgCard with find ID {$findId}\n";

            yield $tcgCard;
        }

        $this->dm->flush();
        echo "Persisted all tcgCards.\n";
    }

    private function loadDataSet(string $source): array
    {
        $data = json_decode(file_get_contents($source), true);

        return $data;
    }
}
