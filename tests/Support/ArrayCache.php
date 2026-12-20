<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests\Support;

/**
 * Cache with the methods of a PSR-16 cache that does not implement the PSR interface.
 */
final class ArrayCache
{
    /**
     * @var array<string, mixed>
     */
    public array $items = [];

    /**
     * @var list<string>
     */
    public array $keys = [];

    public bool $broken = false;

    /**
     * @param mixed $default
     *
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        $this->guard($key);

        return array_key_exists($key, $this->items) ? $this->items[$key] : $default;
    }

    /**
     * @param mixed $value
     * @param mixed $ttl
     */
    public function set(string $key, $value, $ttl = null): bool
    {
        $this->guard($key);
        $this->items[$key] = $value;

        return true;
    }

    public function delete(string $key): bool
    {
        $this->guard($key);
        unset($this->items[$key]);

        return true;
    }

    private function guard(string $key): void
    {
        if ($this->broken) {
            throw new \RuntimeException('cache backend is down');
        }
        $this->keys[] = $key;
    }
}
