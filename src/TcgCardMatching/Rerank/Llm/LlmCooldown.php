<?php

declare(strict_types=1);

namespace App\TcgCardMatching\Rerank\Llm;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Remembers which models answered 429 so that they are skipped for a while (LLM_COOLDOWN seconds, Symfony cache). When
 * the 429 says that the daily free quota is used up, the model is skipped until the next 00:00 UTC, when OpenRouter
 * resets it; that quota belongs to the account, so all free OpenRouter models are skipped together.
 */
final readonly class LlmCooldown
{
    private const string FREE_QUOTA_KEY = 'llm_cooldown_openrouter_free_quota';

    public function __construct(
        private CacheItemPoolInterface $cache,
        #[Autowire('%env(int:LLM_COOLDOWN)%')]
        private int $seconds,
        private ClockInterface $clock,
    ) {
    }

    public function isCoolingDown(LlmModel $model): bool
    {
        if ($this->cache->hasItem($this->key($model))) {
            return true;
        }

        return $this->sharesFreeQuota($model) && $this->cache->hasItem(self::FREE_QUOTA_KEY);
    }

    /**
     * Whether a 429 message says that the daily quota of the free models is used up.
     */
    public static function isDailyQuota(string $message): bool
    {
        return stripos($message, 'free-models-per-day') !== false;
    }

    public function coolDown(LlmModel $model): void
    {
        $item = $this->cache->getItem($this->key($model));
        $item->set(true)->expiresAfter(max(1, $this->seconds));
        $this->cache->save($item);
    }

    /**
     * Cools the model down until the next 00:00 UTC; every free OpenRouter model goes with it, they share the quota.
     */
    public function coolDownUntilMidnight(LlmModel $model): void
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $midnight = $now->setTime(0, 0)->modify('+1 day');
        $key = $this->sharesFreeQuota($model) ? self::FREE_QUOTA_KEY : $this->key($model);
        $item = $this->cache->getItem($key);
        $item->set(true)->expiresAt($midnight);
        $this->cache->save($item);
    }

    private function sharesFreeQuota(LlmModel $model): bool
    {
        return $model->platform === LlmPlatform::OpenRouter && str_ends_with($model->name, ':free');
    }

    private function key(LlmModel $model): string
    {
        return 'llm_cooldown_' . hash('xxh128', $model->label());
    }
}
