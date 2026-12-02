<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank;

use App\TcgCardMatching\Exception\InvalidMatchSettingsException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Builds the chain of second opinions named in MATCH_RERANKER from the ones this installation has (a locator keyed by
 * the names of RerankSettings). A name without an implementation stops the build with a message, so the container
 * refuses to start (bin/console app:match:settings) instead of silently skipping the second opinion.
 */
final readonly class ChainRerankerFactory
{
    public function __construct(
        private RerankSettings $settings,
        private ContainerInterface $available,
        private LoggerInterface $logger,
    ) {
    }

    public function create(): ChainReranker
    {
        return $this->forNames($this->settings->rerankers);
    }

    /**
     * @param list<string> $names the second opinions in the order they are asked, as RerankSettings::parse gives them
     * @param string $source what names them (MATCH_RERANKER, or the option of a command), for the message
     */
    public function forNames(array $names, string $source = 'MATCH_RERANKER'): ChainReranker
    {
        $rerankers = [];
        foreach ($names as $name) {
            if (! $this->available->has($name)) {
                throw InvalidMatchSettingsException::unavailable($source, $name);
            }
            $reranker = $this->available->get($name);
            \assert($reranker instanceof CandidateRerankerInterface);
            $rerankers[] = $reranker;
        }

        return new ChainReranker($rerankers, $this->logger);
    }
}
