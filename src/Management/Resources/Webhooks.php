<?php

declare(strict_types=1);

namespace SSOJet\Management\Resources;

use SSOJet\Exception\ConfigurationException;
use SSOJet\Management\ApiRequester;

/**
 * Webhook subscriptions. Each returned webhook includes its signing `secret`;
 * store it as a secret and pass it to {@see \SSOJet\Webhook::verify()}.
 */
final class Webhooks extends Resource
{
    /**
     * Active webhooks (the API does not paginate this list).
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return self::page($this->api->request('GET', '/project/webhooks'), 'webhooks')->data;
    }

    /**
     * SSOJet generates the signing secret; it is returned in `secret`.
     *
     * @param list<string> $events event names, e.g. `user.created`
     *
     * @return array<string, mixed>
     */
    public function create(string $url, array $events): array
    {
        return $this->api->request('POST', '/project/webhooks', [], self::body($url, $events));
    }

    /**
     * Replaces the URL, events and status.
     *
     * @param list<string> $events
     * @param string|null  $status e.g. `active` or `inactive`
     *
     * @return array<string, mixed>
     */
    public function update(string $webhookId, string $url, array $events, ?string $status = null): array
    {
        return $this->api->request('PUT', ApiRequester::path('/project/webhooks/%s', $webhookId), [], self::body($url, $events) + ['status' => $status]);
    }

    public function delete(string $webhookId): bool
    {
        return self::flag($this->api->request('DELETE', ApiRequester::path('/project/webhooks/%s', $webhookId)), 'is_deleted');
    }

    /**
     * Sends a test delivery and reports how the endpoint answered.
     *
     * @return array<string, mixed> `success`, `status_code`, `duration_ms`, `error`, ...
     */
    public function test(string $webhookId, ?string $event = null): array
    {
        return $this->api->request('POST', ApiRequester::path('/project/webhooks/%s/test', $webhookId), [], ['event' => $event]);
    }

    /**
     * @param list<string> $events
     *
     * @return array{url: string, events: list<string>}
     */
    private static function body(string $url, array $events): array
    {
        $scheme = strtolower((string) parse_url($url, \PHP_URL_SCHEME));
        if ($scheme !== 'https' && $scheme !== 'http') {
            throw new ConfigurationException('url must be an http(s) URL');
        }

        return ['url' => $url, 'events' => self::ids($events, 'events')];
    }
}
