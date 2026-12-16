<?php

declare(strict_types=1);

namespace SSOJet\Management\Resources;

use SSOJet\Management\ApiRequester;
use SSOJet\Management\Page;

/** Membership of users in a tenant, and their roles there. */
final class Members extends Resource
{
    /**
     * Members with their roles.
     *
     * @param array{limit?: int, cursor?: string|null} $params limit 1-50
     */
    public function list(string $tenantId, array $params = []): Page
    {
        return self::page(
            $this->api->request('GET', ApiRequester::path('/tenants/%s/users/list', $tenantId), self::only($params, ['limit', 'cursor'])),
            'users',
        );
    }

    /**
     * @param array{limit?: int} $params
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterate(string $tenantId, array $params = []): \Generator
    {
        return self::paginate(fn (?string $c) => $this->list($tenantId, ['cursor' => $c] + $params), $params['cursor'] ?? null);
    }

    /**
     * Adds existing users as active members, with no roles.
     *
     * @param list<string> $userIds
     */
    public function add(string $tenantId, array $userIds): bool
    {
        return self::flag($this->api->request('POST', ApiRequester::path('/tenants/%s/users', $tenantId), [], [
            'user_ids' => self::ids($userIds, 'userIds'),
        ]), 'is_added');
    }

    /**
     * Removes members. SSOJet refuses to remove a tenant's last owner
     * ({@see \SSOJet\Exception\ConflictException}).
     *
     * @param list<string> $userIds
     */
    public function remove(string $tenantId, array $userIds): bool
    {
        return self::flag($this->api->request('DELETE', ApiRequester::path('/tenants/%s/users', $tenantId), [], [
            'user_ids' => self::ids($userIds, 'userIds'),
        ]), 'is_deleted');
    }

    /**
     * A member's roles in the tenant.
     *
     * @return list<array<string, mixed>>
     */
    public function getRoles(string $tenantId, string $userId): array
    {
        return self::page($this->api->request('GET', ApiRequester::path('/tenants/%s/users/%s/roles', $tenantId, $userId)), 'roles')->data;
    }

    /**
     * Sets a member's roles in the tenant (replacing the previous set).
     *
     * @param list<string> $roleIds
     */
    public function assignRoles(string $tenantId, string $userId, array $roleIds): bool
    {
        return self::flag($this->api->request('POST', ApiRequester::path('/tenants/%s/users/%s/roles', $tenantId, $userId), [], [
            'role_ids' => array_values($roleIds),
        ]), 'is_updated');
    }
}
