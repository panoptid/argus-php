<?php

declare(strict_types=1);

namespace Panoptid\Argus\CircuitBreaker;

/**
 * Small integer key-value store that carries circuit breaker state between requests.
 *
 * Keys contain only the characters A-Z, a-z, 0-9, "_" and "." (no PSR-16 reserved
 * characters "{}()/\@:") and are at most 64 characters long, so they are valid in
 * every PSR-16 cache.
 *
 * Implementations should not throw. The circuit breaker treats any failure of the
 * store as "no state" and keeps the protected call path working.
 *
 * Stores that can offer atomic increments, monotonic maximum updates and single-winner
 * half-open probe leases may implement AtomicStateStoreInterface, which extends this
 * interface.
 */
interface StateStoreInterface
{
    /**
     * @return int|null The stored value, or null when the key is missing or expired.
     */
    public function get(string $key): ?int;

    /**
     * @param int $ttlSeconds Lifetime of the entry in seconds, always positive.
     */
    public function set(string $key, int $value, int $ttlSeconds): void;

    public function delete(string $key): void;
}
