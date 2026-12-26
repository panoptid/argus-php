<?php

declare(strict_types=1);

namespace Panoptid\Argus\CircuitBreaker;

use Panoptid\Argus\Exception\InvalidConfigException;

/**
 * Shares circuit breaker state through any PSR-16 (simple-cache) implementation.
 *
 * The cache is consumed by duck typing: this class does not implement or require the
 * PSR interface, so it works with psr/simple-cache 1.x, 2.x and 3.x alike and adds no
 * dependency to the SDK. Any object with compatible get(), set() and delete() methods
 * is accepted.
 */
final class Psr16StateStore implements StateStoreInterface
{
    /**
     * @var callable
     */
    private $getter;

    /**
     * @var callable
     */
    private $setter;

    /**
     * @var callable
     */
    private $deleter;

    /**
     * @param object $cache A PSR-16 cache (Psr\SimpleCache\CacheInterface), or any object with
     *                      compatible get($key, $default), set($key, $value, $ttl) and
     *                      delete($key) methods.
     *
     * @throws InvalidConfigException When the object has no cache methods.
     */
    public function __construct(object $cache)
    {
        $getter = [$cache, 'get'];
        $setter = [$cache, 'set'];
        $deleter = [$cache, 'delete'];
        if (!is_callable($getter) || !is_callable($setter) || !is_callable($deleter)) {
            throw new InvalidConfigException(
                sprintf(
                    'Argus Psr16StateStore: %s is not a PSR-16 cache; get(), set() and delete() are required.',
                    get_class($cache)
                )
            );
        }

        $this->getter = $getter;
        $this->setter = $setter;
        $this->deleter = $deleter;
    }

    public function get(string $key): ?int
    {
        try {
            $value = ($this->getter)($key, null);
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
            ($this->setter)($key, $value, max(1, $ttlSeconds));
        } catch (\Throwable $e) {
            // The breaker must never break the call it protects.
        }
    }

    public function delete(string $key): void
    {
        try {
            ($this->deleter)($key);
        } catch (\Throwable $e) {
            // See set().
        }
    }
}
