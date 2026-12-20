<?php

declare(strict_types=1);

namespace Panoptid\Argus\CircuitBreaker;

/**
 * Shares circuit breaker state between the requests served by one PHP-FPM pool,
 * through APCu shared memory. No framework and no network round trip are involved.
 *
 * The client picks this store automatically when APCu is loaded and enabled.
 */
final class ApcuStateStore implements StateStoreInterface
{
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
                return $value;
            }

            return is_string($value) && preg_match('/\A-?[0-9]{1,18}\z/', $value) === 1 ? (int) $value : null;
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
}
