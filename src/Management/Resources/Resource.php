<?php

declare(strict_types=1);

namespace SSOJet\Management\Resources;

use SSOJet\Exception\ConfigurationException;
use SSOJet\Management\ApiRequester;
use SSOJet\Management\Page;

/** @internal */
abstract class Resource
{
    public function __construct(protected readonly ApiRequester $api)
    {
    }

    /**
     * @param array<string, mixed> $data
     * @param string               ...$keys where the list lives; the first present key wins
     */
    protected static function page(array $data, string ...$keys): Page
    {
        $items = [];
        foreach ($keys as $key) {
            if (isset($data[$key]) && \is_array($data[$key])) {
                foreach ($data[$key] as $item) {
                    if (\is_array($item)) {
                        /** @var array<string, mixed> $item */
                        $items[] = $item;
                    }
                }
                break;
            }
        }
        $cursor = $data['next_cursor'] ?? null;

        return new Page($items, \is_string($cursor) && $cursor !== '' ? $cursor : null, $data);
    }

    /**
     * Walks every page, yielding items. Stops on the last page, on an empty
     * page, or if the API ever repeats a cursor.
     *
     * @param callable(?string): Page $fetch
     *
     * @return \Generator<int, array<string, mixed>>
     */
    protected static function paginate(callable $fetch, ?string $cursor = null): \Generator
    {
        $seen = [];
        do {
            $page = $fetch($cursor);
            foreach ($page->data as $item) {
                yield $item;
            }
            $cursor = $page->nextCursor;
            if ($cursor === null || $page->data === [] || isset($seen[$cursor])) {
                return;
            }
            $seen[$cursor] = true;
        } while (true);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    protected static function ids(array $ids, string $name): array
    {
        if ($ids === []) {
            throw new ConfigurationException($name . ' must not be empty');
        }
        foreach ($ids as $id) {
            if (!\is_string($id) || $id === '') {
                throw new ConfigurationException($name . ' must contain non-empty strings');
            }
        }

        return array_values($ids);
    }

    /**
     * Keeps only the listed keys of $params.
     *
     * @param array<string, mixed> $params
     * @param list<string>         $allowed
     *
     * @return array<string, mixed>
     */
    protected static function only(array $params, array $allowed): array
    {
        $unknown = array_diff(array_keys($params), $allowed);
        if ($unknown !== []) {
            throw new ConfigurationException(sprintf('Unknown parameter(s): %s; allowed: %s', implode(', ', $unknown), implode(', ', $allowed)));
        }

        return $params;
    }

    /** @param array<string, mixed> $data */
    protected static function flag(array $data, string $key): bool
    {
        return ($data[$key] ?? false) === true;
    }
}
