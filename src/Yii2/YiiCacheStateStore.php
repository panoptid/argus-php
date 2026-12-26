<?php

declare(strict_types=1);

namespace Panoptid\Argus\Yii2;

use Panoptid\Argus\CircuitBreaker\StateStoreInterface;
use Yii;
use yii\caching\CacheInterface;

/**
 * Keeps circuit breaker state in a Yii2 cache component.
 *
 * The component is looked up on every call instead of once, so a cache that is
 * missing, misconfigured or temporarily down (Redis, Memcached) only disables the
 * breaker for that call. Nothing thrown by the cache ever reaches the caller.
 */
final class YiiCacheStateStore implements StateStoreInterface
{
    /**
     * @var CacheInterface|string|null
     */
    private $cache;

    /**
     * @param CacheInterface|string|null $cache A cache instance, the id of an application
     *                                          component ("cache" by default), or null to keep no state.
     */
    public function __construct($cache = 'cache')
    {
        $this->cache = $cache;
    }

    public function get(string $key): ?int
    {
        try {
            $cache = $this->resolve();
            if ($cache === null) {
                return null;
            }
            $value = $cache->get($key);
            if (is_int($value)) {
                return max(0, $value);
            }

            return is_string($value) && preg_match('/\A[0-9]{1,18}\z/', $value) === 1 ? (int) $value : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function set(string $key, int $value, int $ttlSeconds): void
    {
        try {
            $cache = $this->resolve();
            if ($cache !== null) {
                $cache->set($key, $value, max(1, $ttlSeconds));
            }
        } catch (\Throwable $e) {
            // The breaker must never break the call it protects.
        }
    }

    public function delete(string $key): void
    {
        try {
            $cache = $this->resolve();
            if ($cache !== null) {
                $cache->delete($key);
            }
        } catch (\Throwable $e) {
            // See set().
        }
    }

    private function resolve(): ?CacheInterface
    {
        $cache = $this->cache;
        if ($cache instanceof CacheInterface) {
            return $cache;
        }
        if (!is_string($cache) || $cache === '') {
            return null;
        }

        $app = Yii::$app;
        if ($app === null || !$app->has($cache)) {
            return null;
        }
        $component = $app->get($cache, false);

        return $component instanceof CacheInterface ? $component : null;
    }
}
