<?php

declare(strict_types=1);

namespace Panoptid\Argus\CircuitBreaker;

/**
 * Keeps circuit breaker state in the memory of the current PHP process.
 *
 * This is the right store for long-running workers (queue consumers, RoadRunner,
 * Swoole, FrankenPHP worker mode). Under PHP-FPM the state is lost at the end of each
 * request, so the breaker cannot protect the next one: use ApcuStateStore, a PSR-16
 * cache or your framework cache there.
 */
final class InMemoryStateStore implements StateStoreInterface
{
    /**
     * @var array<string, array{0: int, 1: int}> key => [value, expiresAt]
     */
    private array $items = [];

    /**
     * @var callable|null
     */
    private $clock;

    /**
     * @param callable|null $clock Returns the current Unix time; for tests.
     */
    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock;
    }

    public function get(string $key): ?int
    {
        if (!isset($this->items[$key])) {
            return null;
        }
        [$value, $expiresAt] = $this->items[$key];
        if ($expiresAt <= $this->now()) {
            unset($this->items[$key]);

            return null;
        }

        return $value;
    }

    public function set(string $key, int $value, int $ttlSeconds): void
    {
        $this->items[$key] = [$value, $this->now() + max(1, $ttlSeconds)];
    }

    public function delete(string $key): void
    {
        unset($this->items[$key]);
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
