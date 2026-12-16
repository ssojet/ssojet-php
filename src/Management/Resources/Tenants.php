<?php

declare(strict_types=1);

namespace SSOJet\Management\Resources;

use SSOJet\Exception\ConfigurationException;
use SSOJet\Management\ApiRequester;
use SSOJet\Management\Page;

/** Tenants (organizations): your customers' workspaces. */
final class Tenants extends Resource
{
    /**
     * @param array{limit?: int, cursor?: string|null, search?: string, search_field?: string} $params limit 1-500
     */
    public function list(array $params = []): Page
    {
        return self::page($this->api->request('GET', '/tenants', self::only($params, ['limit', 'cursor', 'search', 'search_field'])), 'tenants');
    }

    /**
     * @param array{limit?: int, search?: string, search_field?: string} $params
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterate(array $params = []): \Generator
    {
        return self::paginate(fn (?string $c) => $this->list(['cursor' => $c] + $params), $params['cursor'] ?? null);
    }

    /** @return array<string, mixed> */
    public function get(string $tenantId): array
    {
        return $this->api->request('GET', ApiRequester::path('/tenants/%s', $tenantId));
    }

    /**
     * @param array<string, mixed> $attributes `name` and `domains` (required), `display_name`, `external_id`, `metadata`, `rules`, `user_ids` (initial owners)
     *
     * @return array<string, mixed>
     */
    public function create(array $attributes): array
    {
        if (!isset($attributes['name']) || !\is_string($attributes['name']) || trim($attributes['name']) === '') {
            throw new ConfigurationException('name is required');
        }
        if (!isset($attributes['domains']) || !\is_array($attributes['domains']) || $attributes['domains'] === []) {
            throw new ConfigurationException('at least one domain is required');
        }

        return $this->api->request('POST', '/tenants', [], $attributes);
    }

    /**
     * @param array<string, mixed> $attributes any of `name`, `display_name`, `domains`, `external_id`, `metadata`, `rules`
     *
     * @return array<string, mixed>
     */
    public function update(string $tenantId, array $attributes): array
    {
        return $this->api->request('PUT', ApiRequester::path('/tenants/%s', $tenantId), [], $attributes);
    }

    public function delete(string $tenantId): bool
    {
        return self::flag($this->api->request('DELETE', ApiRequester::path('/tenants/%s', $tenantId)), 'is_deleted');
    }
}
