<?php

declare(strict_types=1);

namespace Panoptid\Argus\CircuitBreaker;

/**
 * Shares circuit breaker state between the requests served by one PHP-FPM pool,
 * through APCu shared memory. No framework and no network round trip are involved.
 *
 * Implements AtomicStateStoreInterface using apcu_add(), apcu_inc() and apcu_cas()
 * so concurrent workers never lose failure counts, never shorten an active open
 * window, and send at most one half-open probe request at a time.
 *
 * The client picks this store automatically when APCu is loaded and enabled.
 */
final class ApcuStateStore implements AtomicStateStoreInterface
{
    private const MAX_CAS_ATTEMPTS = 8;

    /**
     * Whether APCu is loaded and enabled for the current SAPI
     * (the command line needs apc.enable_cli=1).
     */
    public static function isAvailable(): bool
    {
        try {
            return function_exists('apcu_enabled')
                && function_exists('apcu_fetch')
                && function_exists('apcu_store')
                && function_exists('apcu_add')
                && function_exists('apcu_inc')
                && function_exists('apcu_cas')
                && function_exists('apcu_delete')
                && apcu_enabled();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function get(string $key): ?int
    {
        try {
            $found = false;
            $value = apcu_fetch($key, $found);
            if (!$found) {
                return null;
            }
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
            apcu_store($key, $value, max(1, $ttlSeconds));
        } catch (\Throwable $e) {
            // The breaker must never break the call it protects.
        }
    }

    public function delete(string $key): void
    {
        try {
            apcu_delete($key);
        } catch (\Throwable $e) {
            // See set().
        }
    }

    public function increment(string $key, int $ttlSeconds, int $maxValue): ?int
    {
        $ttl = max(1, $ttlSeconds);
        $ceiling = max(1, $maxValue);

        try {
            if (apcu_add($key, 1, $ttl) === true) {
                return 1;
            }

            // Inspect before apcu_inc() to prevent C-level signed wraparound at PHP_INT_MAX
            // and recover cleanly from corrupt negative or non-integer cache entries.
            $found = false;
            $raw = apcu_fetch($key, $found);
            if (!$found) {
                if (apcu_add($key, 1, $ttl) === true) {
                    return 1;
                }
                $found = false;
                $raw = apcu_fetch($key, $found);
                if (!$found) {
                    return null;
                }
            }

            if (!is_int($raw)) {
                $current = is_string($raw) && preg_match('/\A[0-9]{1,18}\z/', $raw) === 1 ? (int) $raw : 0;
                $next = $current >= $ceiling ? $ceiling : $current + 1;

                return apcu_store($key, $next, $ttl) === true ? $next : null;
            }

            if ($raw < 0) {
                if (apcu_cas($key, $raw, 1)) {
                    return 1;
                }
                $found = false;
                $raw = apcu_fetch($key, $found);
                if (!$found) {
                    return apcu_add($key, 1, $ttl) === true ? 1 : null;
                }
                if (!is_int($raw) || $raw < 0) {
                    return apcu_store($key, 1, $ttl) === true ? 1 : null;
                }
            }

            if ($raw >= $ceiling) {
                if ($raw > $ceiling) {
                    apcu_cas($key, $raw, $ceiling);
                }

                return $ceiling;
            }

            $success = false;
            $next = apcu_inc($key, 1, $success, $ttl);
            if (!$success || !is_int($next)) {
                return null;
            }
            if ($next < 0) {
                apcu_store($key, $ceiling, $ttl);

                return $ceiling;
            }
            if ($next > $ceiling) {
                apcu_cas($key, $next, $ceiling);

                return $ceiling;
            }

            return $next;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function setIntMax(string $key, int $value, int $ttlSeconds): void
    {
        $ttl = max(1, $ttlSeconds);
        $target = max(0, $value);

        try {
            if (apcu_add($key, $target, $ttl) === true) {
                return;
            }

            for ($attempt = 0; $attempt < self::MAX_CAS_ATTEMPTS; $attempt++) {
                $found = false;
                $raw = apcu_fetch($key, $found);
                if (!$found) {
                    if (apcu_add($key, $target, $ttl) === true) {
                        return;
                    }
                    continue;
                }

                if (!is_int($raw)) {
                    $current = is_string($raw) && preg_match('/\A[0-9]{1,18}\z/', $raw) === 1 ? (int) $raw : 0;
                    if ($current >= $target) {
                        return;
                    }
                    apcu_store($key, $target, $ttl);

                    return;
                }

                if ($raw >= $target) {
                    return;
                }

                if (apcu_cas($key, $raw, $target)) {
                    return;
                }
            }
        } catch (\Throwable $e) {
            // The breaker must never break the call it protects.
        }
    }

    public function acquireProbeLease(string $key, int $ttlSeconds): bool
    {
        try {
            return apcu_add($key, 1, max(1, $ttlSeconds)) === true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
