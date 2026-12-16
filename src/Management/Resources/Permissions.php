<?php

declare(strict_types=1);

namespace SSOJet\Management\Resources;

use SSOJet\Exception\ConfigurationException;
use SSOJet\Management\ApiRequester;
use SSOJet\Management\Page;

final class Permissions extends Resource
{
    /** @param array{limit?: int, cursor?: string|null} $params limit 1-50 */
    public function list(array $params = []): Page
    {
        return self::page($this->api->request('GET', '/permissions', self::only($params, ['limit', 'cursor'])), 'permissions');
    }

    /**
     * @param array{limit?: int} $params
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterate(array $params = []): \Generator
    {
        return self::paginate(fn (?string $c) => $this->list(['cursor' => $c] + $params), $params['cursor'] ?? null);
    }

    /** @return array<string, mixed> */
    public function get(string $permissionId): array
    {
        return $this->api->request('GET', ApiRequester::path('/permissions/%s', $permissionId));
    }

    /**
     * @param array<string, mixed> $attributes `name` (required), `description`, `is_active`, `is_default`
     *
     * @return array<string, mixed>
     */
    public function create(array $attributes): array
    {
        if (!isset($attributes['name']) || !\is_string($attributes['name']) || trim($attributes['name']) === '') {
            throw new ConfigurationException('name is required');
        }

        return $this->api->request('POST', '/permissions', [], $attributes);
    }

    /**
     * @param array<string, mixed> $attributes `name`, `description`, `is_active`
     *
     * @return array<string, mixed>
     */
    public function update(string $permissionId, array $attributes): array
    {
        return $this->api->request('PUT', ApiRequester::path('/permissions/%s', $permissionId), [], $attributes);
    }

    public function delete(string $permissionId): bool
    {
        return self::flag($this->api->request('DELETE', ApiRequester::path('/permissions/%s', $permissionId)), 'is_deleted');
    }
}
