<?php

declare(strict_types=1);

namespace SSOJet\Management\Resources;

use SSOJet\Exception\ConfigurationException;
use SSOJet\Management\ApiRequester;
use SSOJet\Management\Page;

/** Users of the environment. */
final class Users extends Resource
{
    private const LIST_PARAMS = ['limit', 'cursor', 'search', 'search_field', 'email'];

    /** Fields that PUT /users/{id} replaces wholesale. */
    private const EDITABLE = ['email', 'phone', 'first_name', 'last_name', 'avatar_url', 'user_metadata', 'is_active'];

    /**
     * @param array{limit?: int, cursor?: string|null, search?: string, search_field?: string, email?: string} $params limit 1-500
     */
    public function list(array $params = []): Page
    {
        return self::page($this->api->request('GET', '/users', self::only($params, self::LIST_PARAMS)), 'users');
    }

    /**
     * Every user, fetching pages lazily.
     *
     * @param array{limit?: int, search?: string, search_field?: string, email?: string} $params
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterate(array $params = []): \Generator
    {
        return self::paginate(fn (?string $c) => $this->list(['cursor' => $c] + $params), $params['cursor'] ?? null);
    }

    /** @return array<string, mixed> */
    public function get(string $userId): array
    {
        return $this->api->request('GET', ApiRequester::path('/users/%s', $userId));
    }

    /**
     * @param array<string, mixed> $attributes `email` (required), `phone`, `first_name`, `last_name`, `avatar_url`, `user_metadata`, `identities`, `is_active`
     *
     * @return array<string, mixed>
     */
    public function create(array $attributes): array
    {
        if (!isset($attributes['email']) || !\is_string($attributes['email']) || trim($attributes['email']) === '') {
            throw new ConfigurationException('email is required');
        }

        return $this->api->request('POST', '/users', [], $attributes);
    }

    /**
     * Updates a user, changing only the fields given.
     *
     * The API replaces the whole record and blanks any field left out, so this
     * reads the user first and sends the current values for the fields you did
     * not pass. Two concurrent updates can therefore still overwrite each other.
     *
     * @param array<string, mixed> $attributes any of `email`, `phone`, `first_name`, `last_name`, `avatar_url`, `user_metadata`, `is_active`, `identities`
     *
     * @return array<string, mixed>
     */
    public function update(string $userId, array $attributes): array
    {
        $current = $this->get($userId);
        $body = [];
        foreach (self::EDITABLE as $field) {
            if (\array_key_exists($field, $current)) {
                $body[$field] = $current[$field];
            }
        }

        return $this->api->request('PUT', ApiRequester::path('/users/%s', $userId), [], array_merge($body, $attributes));
    }

    public function delete(string $userId): bool
    {
        return self::flag($this->api->request('DELETE', ApiRequester::path('/users/%s', $userId)), 'is_deleted');
    }

    /**
     * The user's tenant memberships.
     *
     * @return list<array<string, mixed>>
     */
    public function listTenants(string $userId): array
    {
        return self::page($this->api->request('GET', ApiRequester::path('/users/%s/tenants', $userId)), 'tenants')->data;
    }

    /**
     * GET /users/{id}/roles. The API currently answers this with the user's
     * tenant memberships; prefer {@see Members::getRoles()} for one tenant.
     *
     * @return array<string, mixed> the raw response
     */
    public function listRoles(string $userId): array
    {
        return $this->api->request('GET', ApiRequester::path('/users/%s/roles', $userId));
    }

    /**
     * GET /users/{id}/permissions. Same caveat as {@see listRoles()}.
     *
     * @return array<string, mixed> the raw response
     */
    public function listPermissions(string $userId): array
    {
        return $this->api->request('GET', ApiRequester::path('/users/%s/permissions', $userId));
    }

    /**
     * Sets the user's roles in a tenant.
     *
     * @param list<string> $roleIds
     *
     * @return array<string, mixed> the updated user
     */
    public function assignRoles(string $userId, string $tenantId, array $roleIds): array
    {
        if ($tenantId === '') {
            throw new ConfigurationException('tenantId must not be empty');
        }

        return $this->api->request('PUT', ApiRequester::path('/users/%s/roles', $userId), [], [
            'tenant_id' => $tenantId,
            'role_ids' => array_values($roleIds),
        ]);
    }
}
