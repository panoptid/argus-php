<?php

declare(strict_types=1);

namespace Panoptid\Argus\CircuitBreaker;

use Panoptid\Argus\Log\LoggerAdapter;

/**
 * Fail-open circuit breaker shared by /v1/evaluate, /v1/events and /v1/netintel.
 *
 * While the breaker is open the client skips the network entirely and answers
 * "allow", so an Argus outage costs your users nothing but the first few timeouts.
 *
 *  - It opens after `failureThreshold` consecutive transport errors or 5xx responses.
 *  - It opens at once on a configuration error (401, 403, 404) and on 429, for as
 *    long as the caller asks.
 *  - When the open period ends, the first failure opens it again immediately; a
 *    success closes it for good.
 *
 * State is namespaced by the SHA-256 of the base URL and the API key, the same digest
 * as the Go and .NET SDKs use, so two endpoints or two API keys sharing one cache
 * (staging and production, two applications, a key rotation) never influence each
 * other. A failing store is treated as "closed" and never propagates an exception.
 *
 * The store is trusted no further than MAX_OPEN_SECONDS: an "open until" value further
 * in the future (a clock that jumped back, a corrupt or foreign cache entry) is cut
 * down to that, so protection can never be switched off for good.
 */
final class CircuitBreaker
{
    /**
     * Lifetime of the consecutive failure counter.
     */
    public const FAILURE_WINDOW_SECONDS = 60;

    /**
     * Longest period the breaker ever stays open, whatever the caller or the store says.
     */
    public const MAX_OPEN_SECONDS = 3600;

    private const KEY_PREFIX = 'argus.cb.';

    /**
     * Hexadecimal characters of the namespace digest: 12 bytes, as in the other SDKs.
     */
    private const NAMESPACE_LENGTH = 24;

    private StateStoreInterface $store;

    private string $namespace;

    private int $failureThreshold;

    private int $openSeconds;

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
     */
    public function __construct(
        StateStoreInterface $store,
        string $baseUrl,
        int $failureThreshold = 5,
        int $openSeconds = 15,
        ?LoggerAdapter $logger = null,
        ?callable $clock = null,
        #[\SensitiveParameter]
        string $apiKey = ''
    ) {
        $this->store = $store;
        $this->namespace = self::namespaceFor($baseUrl, $apiKey);
        $this->failureThreshold = max(1, $failureThreshold);
        $this->openSeconds = self::clampSeconds($openSeconds);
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

    public function getFailuresKey(): string
    {
        return self::KEY_PREFIX . $this->namespace . '.fails';
    }

    public function getOpenUntilKey(): string
    {
        return self::KEY_PREFIX . $this->namespace . '.open';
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
     * Seconds until the breaker closes, 0 when it is closed.
     */
    public function getRemainingOpenSeconds(): int
    {
        try {
            $now = $this->now();
            $openUntil = $this->readOpenUntil($now);

            return $openUntil === null ? 0 : max(0, $openUntil - $now);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Records a healthy response and resets the consecutive failure counter.
     */
    public function recordSuccess(): void
    {
        try {
            $this->store->delete($this->getFailuresKey());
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
            $failures = ($this->store->get($this->getFailuresKey()) ?? 0) + 1;
            if ($failures >= $this->failureThreshold) {
                $this->open($this->openSeconds);
                if (!$this->isOpen()) {
                    // The store did not keep the state (cache outage, NullStateStore).
                    return false;
                }
                $this->logger->warning(
                    sprintf(
                        'Argus circuit breaker opened for %d s after %d consecutive failure(s); failing open.',
                        $this->openSeconds,
                        $failures
                    ),
                    ['operation' => 'breaker', 'namespace' => $this->namespace]
                );

                return true;
            }
            $this->store->set($this->getFailuresKey(), $failures, self::FAILURE_WINDOW_SECONDS);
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
            $current = $this->readOpenUntil($now);
            if ($current === null || $current < $now + $seconds) {
                $this->store->set($this->getOpenUntilKey(), $now + $seconds, $seconds);
            }
            // Half-open: once the period ends, a single failure opens the breaker again.
            $this->store->set(
                $this->getFailuresKey(),
                $this->failureThreshold - 1,
                $seconds + self::FAILURE_WINDOW_SECONDS
            );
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
        } catch (\Throwable $e) {
            // A failing store must not affect the caller.
        }
    }

    /**
     * Reads the end of the open period, never further away than MAX_OPEN_SECONDS.
     */
    private function readOpenUntil(int $now): ?int
    {
        $openUntil = $this->store->get($this->getOpenUntilKey());
        if ($openUntil !== null && $openUntil > $now + self::MAX_OPEN_SECONDS) {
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
