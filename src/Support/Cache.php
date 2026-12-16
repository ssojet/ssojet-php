<?php

declare(strict_types=1);

namespace SSOJet\Support;

use Psr\SimpleCache\CacheInterface;

/**
 * A PSR-16 cache when one is supplied, otherwise a per-process array.
 * Cache failures are never fatal: a broken cache only costs a refetch.
 *
 * @internal
 */
final class Cache
{
    /** @var array<string, array{0: mixed, 1: int|null}> */
    private array $local = [];

    public function __construct(
        private readonly ?CacheInterface $cache,
        private readonly \Psr\Clock\ClockInterface $clock,
    ) {
    }

    public static function key(string ...$parts): string
    {
        // PSR-16 reserves {}()/\@: so the key is a hash.
        return 'ssojet_' . hash('sha256', implode("\0", $parts));
    }

    public function get(string $key): mixed
    {
        if ($this->cache !== null) {
            try {
                return $this->cache->get($key);
            } catch (\Throwable) {
                return null;
            }
        }
        if (!isset($this->local[$key])) {
            return null;
        }
        [$value, $expiresAt] = $this->local[$key];
        if ($expiresAt !== null && $expiresAt <= $this->clock->now()->getTimestamp()) {
            unset($this->local[$key]);

            return null;
        }

        return $value;
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        $ttl = max(1, $ttl);
        if ($this->cache !== null) {
            try {
                $this->cache->set($key, $value, $ttl);
            } catch (\Throwable) {
                // Ignored: see class comment.
            }

            return;
        }
        $this->local[$key] = [$value, $this->clock->now()->getTimestamp() + $ttl];
    }

    public function delete(string $key): void
    {
        if ($this->cache !== null) {
            try {
                $this->cache->delete($key);
            } catch (\Throwable) {
                // Ignored.
            }

            return;
        }
        unset($this->local[$key]);
    }
}
