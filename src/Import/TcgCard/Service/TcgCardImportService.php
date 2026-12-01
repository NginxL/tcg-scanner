<?php

declare(strict_types=1);

namespace App\Import\TcgCard\Service;

use App\Import\TcgCard\Loader\CardLoaderInterface;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ORM\EntityManagerInterface;

final readonly class TcgCardImportService
{
    public function __construct(
        private CardLoaderInterface $cardLoader,
        private EntityManagerInterface $entityManager,
        private DocumentManager $documentManager,
    ) {
    }

    public function import(string $filePath, string $language): int
    {
        $this->ensureIndexes();

        $count = 0;
        foreach ($this->cardLoader->load($filePath, [
            'language' => $language,
        ]) as $card) {
            ++$count;
        }

        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->documentManager->flush();
        $this->documentManager->clear();

        return $count;
    }

    private function ensureIndexes(): void
    {
        $schemaManager = $this->documentManager->getSchemaManager();
        $schemaManager->ensureIndexes();
        $schemaManager->createSearchIndexes();
    }
}
