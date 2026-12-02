<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Remembers which models answered 429 so that they are skipped for a while (LLM_COOLDOWN seconds, Symfony cache).
 */
final readonly class LlmCooldown
{
    public function __construct(
        private CacheItemPoolInterface $cache,
        #[Autowire('%env(int:LLM_COOLDOWN)%')]
        private int $seconds,
    ) {
    }

    public function isCoolingDown(LlmModel $model): bool
    {
        return $this->cache->hasItem($this->key($model));
    }

    public function coolDown(LlmModel $model): void
    {
        $item = $this->cache->getItem($this->key($model));
        $item->set(true)->expiresAfter(max(1, $this->seconds));
        $this->cache->save($item);
    }

    private function key(LlmModel $model): string
    {
        return 'llm_cooldown_' . hash('xxh128', $model->label());
    }
}
