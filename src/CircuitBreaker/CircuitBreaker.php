<?php

declare(strict_types=1);

namespace Panoptid\Argus\CircuitBreaker;

use Panoptid\Argus\Log\LoggerAdapter;

/**
 * Fail-open circuit breaker, isolated per Argus route ("evaluate", "events", "netintel").
 *
 * While a route's breaker is open the client skips the network for that route and
 * answers "allow" (or skips / returns null), so an outage on one route never blocks
 * users or trips another route.
 *
 *  - It opens after `failureThreshold` consecutive transport errors or 5xx responses.
 *  - It opens after `misconfigurationThreshold` consecutive configuration errors
 *    (401, 403, 404), and immediately on 429 for as long as the caller asks.
 *  - When the open period ends (half-open), an AtomicStateStoreInterface allows only a
 *    single worker to hold the probe lease at a time; the first failure opens it again
 *    immediately, and a success closes it for good and clears both failure counters.
 *
 * State is namespaced by the SHA-256 of the base URL and the API key (the same digest
 * the Go and .NET SDKs use) plus the optional route segment, using dot-separated keys
 * (`argus.cb.<namespace>.<route>.fails`, `.open`, `.misconfig`, `.probe`) that contain
 * only `[A-Za-z0-9_.]` and zero PSR-16 reserved characters. Two endpoints, two API keys,
 * or two routes sharing one cache never influence each other. A failing store is treated
 * as "closed" and never propagates an exception.
 *
 * The store is trusted no further than MAX_OPEN_SECONDS: an "open until" value further
 * in the future (a clock that jumped back, a corrupt or foreign cache entry) is cut
 * down to that, so protection can never be switched off for good.
 */
final class CircuitBreaker
{
    public const ROUTE_EVALUATE = 'evaluate';
    public const ROUTE_EVENTS = 'events';
    public const ROUTE_NETINTEL = 'netintel';

    /**
     * Lifetime of the consecutive failure counter.
     */
    public const FAILURE_WINDOW_SECONDS = 60;

    /**
     * Longest period the breaker ever stays open, whatever the caller or the store says.
     */
    public const MAX_OPEN_SECONDS = 3600;

    /**
     * Upper bound applied to failure and misconfiguration counters so incrementing near
     * PHP_INT_MAX can never wrap around or overflow to float.
     */
    public const MAX_FAILURE_COUNT = 1000000;

    /**
     * Lifetime of a single-winner half-open probe lease on atomic state stores.
     */
    public const PROBE_LEASE_SECONDS = 10;

    private const KEY_PREFIX = 'argus.cb.';

    /**
     * Hexadecimal characters of the namespace digest: 12 bytes, as in the other SDKs.
     */
    private const NAMESPACE_LENGTH = 24;

    private StateStoreInterface $store;

    private string $namespace;

    private string $route;

    private int $failureThreshold;

    private int $openSeconds;

    private int $misconfigurationThreshold;

    private LoggerAdapter $logger;

    /**
     * @var callable|null
     */
    private $clock;

    /**
     * @param string $baseUrl Normalized base URL of the Argus endpoint.
     * @param callable|null $clock Returns the current Unix time; for tests.
     * @param string $apiKey API key of the client. Only its digest, mixed with the base URL,
     *                       is kept, as the namespace of the cache keys.
     * @param string $route Optional route segment ("evaluate", "events", "netintel") to isolate
     *                      breaker state per route using PSR-16-safe dot-separated keys.
     * @param int $misconfigurationThreshold Consecutive 401/403/404 responses needed to open the breaker.
     */
    public function __construct(
        StateStoreInterface $store,
        string $baseUrl,
        int $failureThreshold = 5,
        int $openSeconds = 15,
        ?LoggerAdapter $logger = null,
        ?callable $clock = null,
        #[\SensitiveParameter]
        string $apiKey = '',
        string $route = '',
        int $misconfigurationThreshold = 2
    ) {
        $this->store = $store;
        $this->namespace = self::namespaceFor($baseUrl, $apiKey);
        $this->route = self::normalizeRoute($route);
        $this->failureThreshold = max(1, min($failureThreshold, self::MAX_FAILURE_COUNT));
        $this->openSeconds = self::clampSeconds($openSeconds);
        $this->misconfigurationThreshold = max(1, min($misconfigurationThreshold, self::MAX_FAILURE_COUNT));
        $this->logger = $logger ?? new LoggerAdapter();
        $this->clock = $clock;
    }

    /**
     * Namespace of the cache keys: the first 24 hexadecimal characters of
     * SHA-256(baseUrl . "\n" . apiKey), the digest the Go and .NET SDKs use too.
     */
    public static function namespaceFor(
        string $baseUrl,
        #[\SensitiveParameter]
        string $apiKey = ''
    ): string {
        return substr(hash('sha256', $baseUrl . "\n" . $apiKey), 0, self::NAMESPACE_LENGTH);
    }

    /**
     * Namespace of the endpoint and API key this breaker protects (see namespaceFor()).
     */
    public function getNamespace(): string
    {
        return $this->namespace;
    }

    /**
     * Route segment isolated by this breaker ("evaluate", "events", "netintel"), or "" when un-scoped.
     */
    public function getRoute(): string
    {
        return $this->route;
    }

    public function getFailuresKey(): string
    {
        return $this->keyPrefix() . '.fails';
    }

    public function getOpenUntilKey(): string
    {
        return $this->keyPrefix() . '.open';
    }

    public function getMisconfigKey(): string
    {
        return $this->keyPrefix() . '.misconfig';
    }

    public function getProbeKey(): string
    {
        return $this->keyPrefix() . '.probe';
    }

    public function isOpen(): bool
    {
        try {
            $now = $this->now();
            $openUntil = $this->readOpenUntil($now);

            return $openUntil !== null && $openUntil > $now;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Checks whether an outgoing request should be attempted for this route.
     *
     * Returns false while the breaker is actively open. In half-open state (after the open
     * period ends), stores implementing AtomicStateStoreInterface grant a single-winner
     * probe lease so at most one worker probes at a time while concurrent workers fail open.
     * Plain StateStoreInterface implementations fall back to allowing requests once the
     * open period ends.
     */
    public function allowRequest(): bool
    {
        try {
            $now = $this->now();
            $openUntil = $this->readOpenUntil($now);
            if ($openUntil === null) {
                return true;
            }
            if ($openUntil > $now) {
                return false;
            }
            if ($this->store instanceof AtomicStateStoreInterface
                && ($now - $openUntil) < self::FAILURE_WINDOW_SECONDS
            ) {
                return $this->store->acquireProbeLease($this->getProbeKey(), self::PROBE_LEASE_SECONDS);
            }

            return true;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Seconds until the breaker closes, 0 when it is closed.
     */
    public function getRemainingOpenSeconds(): int
    {
        try {
            $now = $this->now();
            $openUntil = $this->readOpenUntil($now);

            return $openUntil === null || $openUntil <= $now ? 0 : $openUntil - $now;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Records a healthy response and resets the consecutive failure counters.
     *
     * An in-flight success arriving while the breaker is actively open (openUntil > now)
     * is ignored so it can never clear an active open window written by another worker.
     */
    public function recordSuccess(): void
    {
        try {
            $now = $this->now();
            $openUntil = $this->readOpenUntil($now);
            if ($openUntil !== null && $openUntil > $now) {
                return;
            }
            $this->store->delete($this->getFailuresKey());
            $this->store->delete($this->getMisconfigKey());
            if ($openUntil !== null) {
                $this->store->delete($this->getOpenUntilKey());
                if ($this->store instanceof AtomicStateStoreInterface) {
                    $this->store->delete($this->getProbeKey());
                }
            }
        } catch (\Throwable $e) {
            // A failing store must not affect the caller.
        }
    }

    /**
     * Records a transport error or a 5xx response.
     *
     * @return bool True when this failure opened the breaker.
     */
    public function recordFailure(): bool
    {
        try {
            $failures = $this->incrementCounter($this->getFailuresKey(), $this->failureThreshold);
            if ($failures === null) {
                return false;
            }
            if ($failures >= $this->failureThreshold) {
                $this->open($this->openSeconds);
                if (!$this->isOpen()) {
                    // The store did not keep the state (cache outage, NullStateStore).
                    return false;
                }
                $context = ['operation' => 'breaker', 'namespace' => $this->namespace];
                if ($this->route !== '') {
                    $context['route'] = $this->route;
                }
                $this->logger->warning(
                    sprintf(
                        'Argus circuit breaker opened for %d s after %d consecutive failure(s); failing open.',
                        $this->openSeconds,
                        $failures
                    ),
                    $context
                );

                return true;
            }
        } catch (\Throwable $e) {
            // A failing store must not affect the caller.
        }

        return false;
    }

    /**
     * Records a configuration error (401, 403 or 404).
     *
     * Opens the breaker for $openSeconds once misconfigurationThreshold consecutive
     * errors occur within FAILURE_WINDOW_SECONDS (or immediately on a half-open probe
     * after a previous misconfiguration open period).
     *
     * @return bool True when this error opened the breaker.
     */
    public function recordMisconfiguration(int $openSeconds): bool
    {
        try {
            $count = $this->incrementCounter($this->getMisconfigKey(), $this->misconfigurationThreshold);
            if ($count === null) {
                return false;
            }
            if ($count >= $this->misconfigurationThreshold) {
                $seconds = self::clampSeconds($openSeconds);
                $this->open($seconds);
                if (!$this->isOpen()) {
                    // The store did not keep the state (cache outage, NullStateStore).
                    return false;
                }
                // Half-open: once the period ends, a single 401/403/404 opens it again.
                $effectiveSeconds = max($seconds, $this->getRemainingOpenSeconds());
                $this->store->set(
                    $this->getMisconfigKey(),
                    $this->misconfigurationThreshold - 1,
                    $effectiveSeconds + self::FAILURE_WINDOW_SECONDS
                );

                return true;
            }
        } catch (\Throwable $e) {
            // A failing store must not affect the caller.
        }

        return false;
    }

    /**
     * Opens the breaker immediately for the given number of seconds.
     *
     * An open period already running is never shortened. The period is clamped to
     * 1..MAX_OPEN_SECONDS.
     */
    public function open(int $seconds): void
    {
        try {
            $seconds = self::clampSeconds($seconds);
            $now = $this->now();
            $targetOpenUntil = $now + $seconds;
            $current = $this->readOpenUntil($now);
            $effectiveOpenUntil = $current !== null && $current > $targetOpenUntil
                ? $current
                : $targetOpenUntil;
            $effectiveSeconds = max($seconds, $effectiveOpenUntil - $now);

            if ($this->store instanceof AtomicStateStoreInterface) {
                $this->store->setIntMax(
                    $this->getOpenUntilKey(),
                    $targetOpenUntil,
                    self::MAX_OPEN_SECONDS + self::FAILURE_WINDOW_SECONDS
                );
            } elseif ($current === null || $current < $targetOpenUntil) {
                $this->store->set(
                    $this->getOpenUntilKey(),
                    $targetOpenUntil,
                    $seconds + self::FAILURE_WINDOW_SECONDS
                );
            }

            // Half-open: once the period ends, a single failure opens the breaker again.
            // Preserve the longer window TTL so a concurrent shorter open() cannot truncate it.
            $this->store->set(
                $this->getFailuresKey(),
                $this->failureThreshold - 1,
                $effectiveSeconds + self::FAILURE_WINDOW_SECONDS
            );

            if ($this->store instanceof AtomicStateStoreInterface) {
                $this->store->delete($this->getProbeKey());
            }
        } catch (\Throwable $e) {
            // A failing store must not affect the caller.
        }
    }

    /**
     * Closes the breaker and forgets every recorded failure.
     */
    public function reset(): void
    {
        try {
            $this->store->delete($this->getOpenUntilKey());
            $this->store->delete($this->getFailuresKey());
            $this->store->delete($this->getMisconfigKey());
            if ($this->store instanceof AtomicStateStoreInterface) {
                $this->store->delete($this->getProbeKey());
            }
        } catch (\Throwable $e) {
            // A failing store must not affect the caller.
        }
    }

    private function incrementCounter(string $key, int $threshold): ?int
    {
        if ($this->store instanceof AtomicStateStoreInterface) {
            $next = $this->store->increment($key, self::FAILURE_WINDOW_SECONDS, self::MAX_FAILURE_COUNT);
            if ($next === null) {
                return null;
            }

            return max(1, min($next, self::MAX_FAILURE_COUNT));
        }

        $current = max(0, $this->store->get($key) ?? 0);
        $next = $current >= self::MAX_FAILURE_COUNT ? self::MAX_FAILURE_COUNT : $current + 1;
        if ($next < $threshold) {
            $this->store->set($key, $next, self::FAILURE_WINDOW_SECONDS);
        }

        return $next;
    }

    private function keyPrefix(): string
    {
        return self::KEY_PREFIX . $this->namespace . ($this->route !== '' ? '.' . $this->route : '');
    }

    private static function normalizeRoute(string $route): string
    {
        if ($route === '') {
            return '';
        }
        $sanitized = preg_replace('/[^A-Za-z0-9_]/', '_', $route);
        if (!is_string($sanitized)) {
            return '';
        }
        $sanitized = trim($sanitized, '_');
        if ($sanitized === '') {
            return '';
        }

        return substr($sanitized, 0, 16);
    }

    /**
     * Reads the end of the open period, never further away than MAX_OPEN_SECONDS.
     */
    private function readOpenUntil(int $now): ?int
    {
        $openUntil = $this->store->get($this->getOpenUntilKey());
        if ($openUntil === null || $openUntil < 0) {
            return null;
        }
        if ($openUntil > $now + self::MAX_OPEN_SECONDS) {
            // No period this SDK opens is that long: the clock jumped back or the entry is
            // corrupt. Rewrite it, so that the breaker closes at the latest in an hour.
            $openUntil = $now + self::MAX_OPEN_SECONDS;
            $this->store->set($this->getOpenUntilKey(), $openUntil, self::MAX_OPEN_SECONDS);
        }

        return $openUntil;
    }

    private static function clampSeconds(int $seconds): int
    {
        return max(1, min($seconds, self::MAX_OPEN_SECONDS));
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
