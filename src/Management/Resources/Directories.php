<?php

declare(strict_types=1);

namespace SSOJet\Management\Resources;

use SSOJet\Management\ApiRequester;
use SSOJet\Management\Page;

/** SCIM directories of a tenant, and the users and groups they synchronise (read-only). */
final class Directories extends Resource
{
    /** @param array{limit?: int, cursor?: string|null} $params limit 1-50 */
    public function list(string $tenantId, array $params = []): Page
    {
        return self::page($this->api->request('GET', ApiRequester::path('/tenants/%s/directories', $tenantId), self::only($params, ['limit', 'cursor'])), 'directories');
    }

    /** @return array<string, mixed> */
    public function get(string $tenantId, string $directoryId): array
    {
        return $this->api->request('GET', ApiRequester::path('/tenants/%s/directories/%s', $tenantId, $directoryId));
    }

    /** @param array{limit?: int, cursor?: string|null} $params */
    public function listUsers(string $tenantId, string $directoryId, array $params = []): Page
    {
        return self::page($this->api->request('GET', ApiRequester::path('/tenants/%s/directories/%s/users', $tenantId, $directoryId), self::only($params, ['limit', 'cursor'])), 'users');
    }

    /**
     * @param array{limit?: int} $params
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterateUsers(string $tenantId, string $directoryId, array $params = []): \Generator
    {
        return self::paginate(fn (?string $c) => $this->listUsers($tenantId, $directoryId, ['cursor' => $c] + $params), $params['cursor'] ?? null);
    }

    /** @return array<string, mixed> */
    public function getUser(string $tenantId, string $directoryId, string $userId): array
    {
        return $this->api->request('GET', ApiRequester::path('/tenants/%s/directories/%s/users/%s', $tenantId, $directoryId, $userId));
    }

    /** @param array{limit?: int, cursor?: string|null} $params */
    public function listGroups(string $tenantId, string $directoryId, array $params = []): Page
    {
        return self::page($this->api->request('GET', ApiRequester::path('/tenants/%s/directories/%s/groups', $tenantId, $directoryId), self::only($params, ['limit', 'cursor'])), 'groups');
    }

    /**
     * @param array{limit?: int} $params
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterateGroups(string $tenantId, string $directoryId, array $params = []): \Generator
    {
        return self::paginate(fn (?string $c) => $this->listGroups($tenantId, $directoryId, ['cursor' => $c] + $params), $params['cursor'] ?? null);
    }

    /** @return array<string, mixed> */
    public function getGroup(string $tenantId, string $directoryId, string $groupId): array
    {
        return $this->api->request('GET', ApiRequester::path('/tenants/%s/directories/%s/groups/%s', $tenantId, $directoryId, $groupId));
    }
}
