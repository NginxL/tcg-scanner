<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Remembers (Symfony cache, 24 hours) which models refused picture URLs: some free OpenRouter endpoints answer 404
 * "No endpoints found that support image URLs". Those models get the candidates by name only from then on, so that
 * later photos do not run into the same failing request first.
 */
final readonly class LlmImageUrlSupport
{
    private const int REMEMBER_SECONDS = 86400;

    public function __construct(
        private CacheItemPoolInterface $cache,
    ) {
    }

    public static function isRefusal(string $message): bool
    {
        return stripos($message, 'support image urls') !== false;
    }

    public function accepts(LlmModel $model): bool
    {
        return ! $this->cache->hasItem($this->key($model));
    }

    public function markRefused(LlmModel $model): void
    {
        $item = $this->cache->getItem($this->key($model));
        $item->set(true)->expiresAfter(self::REMEMBER_SECONDS);
        $this->cache->save($item);
    }

    private function key(LlmModel $model): string
    {
        return 'llm_no_image_urls_' . hash('xxh128', $model->label());
    }
}
