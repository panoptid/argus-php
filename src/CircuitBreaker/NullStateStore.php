<?php

declare(strict_types=1);

namespace Panoptid\Argus\CircuitBreaker;

/**
 * Remembers nothing, which turns the circuit breaker off.
 *
 * Every call is attempted and bounded only by the configured timeouts.
 */
final class NullStateStore implements StateStoreInterface
{
    public function get(string $key): ?int
    {
        return null;
    }

    public function set(string $key, int $value, int $ttlSeconds): void
    {
    }

    public function delete(string $key): void
    {
    }
}
