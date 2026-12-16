<?php

declare(strict_types=1);

namespace SSOJet\Management\Resources;

use SSOJet\Exception\ConfigurationException;
use SSOJet\Management\ApiRequester;
use SSOJet\Management\Page;

final class Roles extends Resource
{
    /** @param array{limit?: int, cursor?: string|null} $params limit 1-50 */
    public function list(array $params = []): Page
    {
        return self::page($this->api->request('GET', '/roles', self::only($params, ['limit', 'cursor'])), 'roles');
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
    public function get(string $roleId): array
    {
        return $this->api->request('GET', ApiRequester::path('/roles/%s', $roleId));
    }

    /**
     * @param array<string, mixed> $attributes `name` (required), `description`, `permission_ids`, `is_active`
     *
     * @return array<string, mixed>
     */
    public function create(array $attributes): array
    {
        if (!isset($attributes['name']) || !\is_string($attributes['name']) || trim($attributes['name']) === '') {
            throw new ConfigurationException('name is required');
        }

        return $this->api->request('POST', '/roles', [], $attributes);
    }

    /**
     * @param array<string, mixed> $attributes `name`, `description`, `permission_ids`, `is_active`
     *
     * @return array<string, mixed>
     */
    public function update(string $roleId, array $attributes): array
    {
        return $this->api->request('PUT', ApiRequester::path('/roles/%s', $roleId), [], $attributes);
    }

    public function delete(string $roleId): bool
    {
        return self::flag($this->api->request('DELETE', ApiRequester::path('/roles/%s', $roleId)), 'is_deleted');
    }

    /**
     * Sets the role's permissions.
     *
     * @param list<string> $permissionIds
     *
     * @return array<string, mixed> the updated role
     */
    public function assignPermissions(string $roleId, array $permissionIds): array
    {
        if ($roleId === '') {
            throw new ConfigurationException('roleId must not be empty');
        }

        return $this->api->request('PUT', '/roles/assignpermission', [], [
            'id' => $roleId,
            'permission_ids' => array_values($permissionIds),
        ]);
    }
}
