<?php

declare(strict_types=1);

namespace App\Import\TcgCard\Loader;

use Symfony\AI\Store\Document\EmbeddableDocumentInterface;

interface CardLoaderInterface
{
    /**
     * @param array<string, mixed> $options
     * @return iterable<EmbeddableDocumentInterface>
     */
    public function load(?string $source = null, array $options = []): iterable;

    public function supports(string $format): bool;
}
