<?php

declare(strict_types=1);

namespace SSOJet\Management\Resources;

use SSOJet\Management\ApiRequester;
use SSOJet\Management\Page;

/**
 * The environment's event log. Requires event logging to be enabled for the
 * environment (otherwise the API answers 404).
 */
final class Events extends Resource
{
    private const FILTERS = ['event', 'tenant_id', 'user_id', 'status', 'email', 'search', 'session_id', 'from', 'to', 'cursor', 'limit'];

    /**
     * Filters: `event` (a name or a list of names), `tenant_id`, `user_id`,
     * `status`, `email`, `search`, `session_id`, `from` and `to`
     * (\DateTimeInterface or RFC 3339 string), `cursor`, `limit` (1-100).
     *
     * @param array<string, mixed> $filters
     */
    public function list(array $filters = []): Page
    {
        return self::page($this->api->request('GET', '/events', self::only($filters, self::FILTERS)), 'events');
    }

    /**
     * @param array<string, mixed> $filters as {@see list()}
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterate(array $filters = []): \Generator
    {
        $cursor = $filters['cursor'] ?? null;

        return self::paginate(fn (?string $c) => $this->list(['cursor' => $c] + $filters), \is_string($cursor) ? $cursor : null);
    }

    /** @return array<string, mixed> */
    public function get(string $eventId): array
    {
        return $this->api->request('GET', ApiRequester::path('/events/%s', $eventId));
    }
}
