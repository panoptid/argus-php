<?php

declare(strict_types=1);

namespace Panoptid\Argus\CircuitBreaker;

/**
 * Optional extension of StateStoreInterface for backends that provide atomic
 * multi-worker operations (for example APCu shared memory across PHP-FPM workers).
 *
 * Implementations that only satisfy StateStoreInterface remain fully supported;
 * CircuitBreaker detects AtomicStateStoreInterface at run time and falls back to
 * plain get()/set()/delete() calls otherwise.
 *
 * All keys follow the same PSR-16-safe contract as StateStoreInterface: only
 * `[A-Za-z0-9_.]`, at most 64 characters long, and zero reserved characters
 * `{}()/\@:`.
 *
 * Implementations should not throw. The circuit breaker treats any failure of the
 * store as "no state" and keeps the protected call path working.
 */
interface AtomicStateStoreInterface extends StateStoreInterface
{
    /**
     * Atomically increments a non-negative integer counter by 1.
     *
     * When the key is missing, expired, negative or non-integer, it is initialized to
     * 1 with $ttlSeconds. The stored and returned value never exceeds $maxValue so
     * incrementing near PHP_INT_MAX never wraps around or overflows to float.
     *
     * @param int $ttlSeconds Lifetime of a newly created entry in seconds, always positive.
     * @param int $maxValue Upper bound applied to the counter, always positive.
     *
     * @return int|null The incremented counter value (1..$maxValue), or null when the store failed.
     */
    public function increment(string $key, int $ttlSeconds, int $maxValue): ?int;

    /**
     * Atomically stores $value only if the key does not exist or its current integer
     * value is smaller than $value (monotonic maximum).
     *
     * Ensures a concurrent shorter open window can never shorten a longer active open
     * window written by another worker.
     *
     * @param int $ttlSeconds Lifetime of a newly created entry in seconds, always positive.
     */
    public function setIntMax(string $key, int $value, int $ttlSeconds): void;

    /**
     * Atomically acquires a single-winner lease for a half-open probe request.
     *
     * Returns true only to the single worker that created the lease key; concurrent
     * workers calling this while the lease is active receive false.
     *
     * @param int $ttlSeconds Lease lifetime in seconds, always positive.
     */
    public function acquireProbeLease(string $key, int $ttlSeconds): bool;
}
