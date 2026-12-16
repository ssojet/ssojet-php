<?php

declare(strict_types=1);

namespace SSOJet\Tests\Support;

use Psr\SimpleCache\CacheInterface;

/** Minimal PSR-16 cache that records TTLs. */
final class ArrayCache implements CacheInterface
{
    /** @var array<string, mixed> */
    public array $values = [];

    /** @var array<string, int|null> */
    public array $ttls = [];

    public bool $broken = false;

    public function get(string $key, mixed $default = null): mixed
    {
        $this->maybeFail();

        return $this->values[$key] ?? $default;
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        $this->maybeFail();
        $this->values[$key] = $value;
        $this->ttls[$key] = \is_int($ttl) ? $ttl : null;

        return true;
    }

    public function delete(string $key): bool
    {
        $this->maybeFail();
        unset($this->values[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->values = [];

        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = $this->get($k, $default);
        }

        return $out;
    }

    /** @param iterable<string, mixed> $values */
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        foreach ($values as $k => $v) {
            $this->set($k, $v, $ttl);
        }

        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $k) {
            $this->delete($k);
        }

        return true;
    }

    public function has(string $key): bool
    {
        return isset($this->values[$key]);
    }

    private function maybeFail(): void
    {
        if ($this->broken) {
            throw new class ('cache down') extends \RuntimeException implements \Psr\SimpleCache\CacheException {
            };
        }
    }
}
