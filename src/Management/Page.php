<?php

declare(strict_types=1);

namespace SSOJet\Management;

/**
 * One page of a list. Pass `$page->nextCursor` as `cursor` for the next one;
 * it is null on the last page. Or use the resource's `iterate()` method.
 *
 * @implements \IteratorAggregate<int, array<string, mixed>>
 */
final class Page implements \IteratorAggregate, \Countable
{
    /**
     * @param list<array<string, mixed>> $data
     * @param array<string, mixed>       $raw  the full response body
     */
    public function __construct(
        public readonly array $data,
        public readonly ?string $nextCursor,
        public readonly array $raw = [],
    ) {
    }

    public function hasMore(): bool
    {
        return $this->nextCursor !== null;
    }

    /** @return \ArrayIterator<int, array<string, mixed>> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->data);
    }

    public function count(): int
    {
        return \count($this->data);
    }
}
