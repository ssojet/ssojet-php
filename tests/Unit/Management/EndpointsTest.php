<?php

declare(strict_types=1);

namespace SSOJet\Tests\Unit\Management;

use PHPUnit\Framework\Attributes\DataProvider;
use SSOJet\Management\ManagementClient;
use SSOJet\Management\Page;

/**
 * Every Management API method: the exact method, path, query and JSON body it sends.
 */
final class EndpointsTest extends ManagementTestCase
{
    /**
     * @return iterable<string, array{0: \Closure(ManagementClient): mixed, 1: string, 2: string, 3: array<string, mixed>, 4: array<mixed>|null, 5: array<mixed>, 6?: mixed}>
     */
    public static function endpoints(): iterable
    {
        $u = 'u1';
        $t = 't1';

        // ---- users
        yield 'users.list' => [fn (ManagementClient $m) => $m->users()->list(['limit' => 100, 'search' => 'ada', 'search_field' => 'email', 'cursor' => 'c1']),
            'GET', '/users', ['limit' => '100', 'search' => 'ada', 'search_field' => 'email', 'cursor' => 'c1'], null,
            ['users' => [['id' => 'u1']], 'next_cursor' => 'c2'], new Page([['id' => 'u1']], 'c2', ['users' => [['id' => 'u1']], 'next_cursor' => 'c2'])];
        yield 'users.get' => [fn (ManagementClient $m) => $m->users()->get($u), 'GET', '/users/u1', [], null, ['id' => 'u1'], ['id' => 'u1']];
        yield 'users.create' => [fn (ManagementClient $m) => $m->users()->create(['email' => 'a@b.co', 'first_name' => 'Ada', 'phone' => null]),
            'POST', '/users', [], ['email' => 'a@b.co', 'first_name' => 'Ada'], ['id' => 'u1'], ['id' => 'u1']];
        yield 'users.delete' => [fn (ManagementClient $m) => $m->users()->delete($u), 'DELETE', '/users/u1', [], null, ['is_deleted' => true], true];
        yield 'users.listTenants' => [fn (ManagementClient $m) => $m->users()->listTenants($u), 'GET', '/users/u1/tenants', [], null,
            ['tenants' => [['id' => 't1']], 'next_cursor' => ''], [['id' => 't1']]];
        yield 'users.listRoles' => [fn (ManagementClient $m) => $m->users()->listRoles($u), 'GET', '/users/u1/roles', [], null, ['tenants' => []], ['tenants' => []]];
        yield 'users.listPermissions' => [fn (ManagementClient $m) => $m->users()->listPermissions($u), 'GET', '/users/u1/permissions', [], null, ['tenants' => []], ['tenants' => []]];
        yield 'users.assignRoles' => [fn (ManagementClient $m) => $m->users()->assignRoles($u, $t, ['r1', 'r2']),
            'PUT', '/users/u1/roles', [], ['tenant_id' => 't1', 'role_ids' => ['r1', 'r2']], ['id' => 'u1'], ['id' => 'u1']];

        // ---- tenants
        yield 'tenants.list' => [fn (ManagementClient $m) => $m->tenants()->list(['limit' => 5]), 'GET', '/tenants', ['limit' => '5'], null, ['tenants' => [], 'next_cursor' => ''], new Page([], null, ['tenants' => [], 'next_cursor' => ''])];
        yield 'tenants.get' => [fn (ManagementClient $m) => $m->tenants()->get($t), 'GET', '/tenants/t1', [], null, ['id' => 't1'], ['id' => 't1']];
        yield 'tenants.create' => [fn (ManagementClient $m) => $m->tenants()->create(['name' => 'acme', 'domains' => ['acme.com'], 'metadata' => ['tier' => 'gold'], 'user_ids' => ['u1']]),
            'POST', '/tenants', [], ['name' => 'acme', 'domains' => ['acme.com'], 'metadata' => ['tier' => 'gold'], 'user_ids' => ['u1']], ['id' => 't1'], ['id' => 't1']];
        yield 'tenants.update' => [fn (ManagementClient $m) => $m->tenants()->update($t, ['display_name' => 'Acme']), 'PUT', '/tenants/t1', [], ['display_name' => 'Acme'], ['id' => 't1'], ['id' => 't1']];
        yield 'tenants.delete' => [fn (ManagementClient $m) => $m->tenants()->delete($t), 'DELETE', '/tenants/t1', [], null, ['is_deleted' => true], true];

        // ---- members
        yield 'members.list' => [fn (ManagementClient $m) => $m->members()->list($t, ['limit' => 50])->data, 'GET', '/tenants/t1/users/list', ['limit' => '50'], null,
            ['users' => [['id' => 'u1', 'tenants' => []]], 'next_cursor' => ''], [['id' => 'u1', 'tenants' => []]]];
        yield 'members.add' => [fn (ManagementClient $m) => $m->members()->add($t, ['u1', 'u2']), 'POST', '/tenants/t1/users', [], ['user_ids' => ['u1', 'u2']], ['is_added' => true], true];
        yield 'members.remove' => [fn (ManagementClient $m) => $m->members()->remove($t, ['u1']), 'DELETE', '/tenants/t1/users', [], ['user_ids' => ['u1']], ['is_deleted' => true], true];
        yield 'members.getRoles' => [fn (ManagementClient $m) => $m->members()->getRoles($t, $u), 'GET', '/tenants/t1/users/u1/roles', [], null,
            ['roles' => [['id' => 'r1', 'name' => 'admin']], 'next_cursor' => ''], [['id' => 'r1', 'name' => 'admin']]];
        yield 'members.assignRoles' => [fn (ManagementClient $m) => $m->members()->assignRoles($t, $u, ['r1']), 'POST', '/tenants/t1/users/u1/roles', [], ['role_ids' => ['r1']], ['is_updated' => true], true];

        // ---- invitations
        yield 'invitations.invite' => [fn (ManagementClient $m) => $m->invitations()->invite($t, ['email' => 'new@acme.com'], ['email' => 'boss@acme.com', 'first_name' => 'B'], ['r1'], ['expire_in_minutes' => 60]),
            'POST', '/tenants/t1/invitations', [], ['invitee' => ['email' => 'new@acme.com'], 'inviter' => ['email' => 'boss@acme.com', 'first_name' => 'B'], 'role_ids' => ['r1'], 'expire_in_minutes' => 60, 'send_invitation_email' => true],
            ['invitation_id' => 'i1'], ['invitation_id' => 'i1']];
        yield 'invitations.invite no email' => [fn (ManagementClient $m) => $m->invitations()->invite($t, ['email' => 'n@a.co'], ['email' => 'b@a.co'], ['r1'], ['send_invitation_email' => false]),
            'POST', '/tenants/t1/invitations', [], ['invitee' => ['email' => 'n@a.co'], 'inviter' => ['email' => 'b@a.co'], 'role_ids' => ['r1'], 'send_invitation_email' => false],
            ['invitation_id' => 'i1'], ['invitation_id' => 'i1']];
        yield 'invitations.list' => [fn (ManagementClient $m) => $m->invitations()->list($t)->data, 'GET', '/tenants/t1/invitations', ['status' => 'pending'], null,
            ['invitation' => [['id' => 'i1']], 'next_cursor' => ''], [['id' => 'i1']]];
        yield 'invitations.list plural key' => [fn (ManagementClient $m) => $m->invitations()->list($t, ['status' => 'expired', 'limit' => 10])->data, 'GET', '/tenants/t1/invitations', ['status' => 'expired', 'limit' => '10'], null,
            ['invitations' => [['id' => 'i2']]], [['id' => 'i2']]];
        yield 'invitations.resend' => [fn (ManagementClient $m) => $m->invitations()->resend($t, 'i1'), 'POST', '/tenants/t1/invitations/resend', [], ['invitation_id' => 'i1'], ['invitation_id' => 'i1'], ['invitation_id' => 'i1']];
        yield 'invitations.revoke' => [fn (ManagementClient $m) => $m->invitations()->revoke($t, 'i1'), 'DELETE', '/tenants/t1/invitations', ['invitation_id' => 'i1'], null, ['is_deleted' => true], true];
        yield 'invitations.accept' => [fn (ManagementClient $m) => $m->invitations()->accept($t, 'i1', 'tok'), 'POST', '/tenants/t1/invitations/accept', [], ['invitation_id' => 'i1', 'invitation_token' => 'tok'], ['accepted' => true], ['accepted' => true]];

        // ---- roles
        yield 'roles.list' => [fn (ManagementClient $m) => $m->roles()->list(['limit' => 50, 'cursor' => 'x'])->nextCursor, 'GET', '/roles', ['limit' => '50', 'cursor' => 'x'], null, ['roles' => [['id' => 'r1']], 'next_cursor' => 'y'], 'y'];
        yield 'roles.get' => [fn (ManagementClient $m) => $m->roles()->get('r1'), 'GET', '/roles/r1', [], null, ['id' => 'r1'], ['id' => 'r1']];
        yield 'roles.create' => [fn (ManagementClient $m) => $m->roles()->create(['name' => 'editor', 'permission_ids' => ['p1'], 'is_active' => true]), 'POST', '/roles', [], ['name' => 'editor', 'permission_ids' => ['p1'], 'is_active' => true], ['id' => 'r1'], ['id' => 'r1']];
        yield 'roles.update' => [fn (ManagementClient $m) => $m->roles()->update('r1', ['description' => 'd']), 'PUT', '/roles/r1', [], ['description' => 'd'], ['id' => 'r1'], ['id' => 'r1']];
        yield 'roles.delete' => [fn (ManagementClient $m) => $m->roles()->delete('r1'), 'DELETE', '/roles/r1', [], null, ['is_deleted' => true], true];
        yield 'roles.assignPermissions' => [fn (ManagementClient $m) => $m->roles()->assignPermissions('r1', ['p1', 'p2']), 'PUT', '/roles/assignpermission', [], ['id' => 'r1', 'permission_ids' => ['p1', 'p2']], ['id' => 'r1'], ['id' => 'r1']];

        // ---- permissions
        yield 'permissions.list' => [fn (ManagementClient $m) => $m->permissions()->list()->data, 'GET', '/permissions', [], null, ['permissions' => [['id' => 'p1']]], [['id' => 'p1']]];
        yield 'permissions.get' => [fn (ManagementClient $m) => $m->permissions()->get('p1'), 'GET', '/permissions/p1', [], null, ['id' => 'p1'], ['id' => 'p1']];
        yield 'permissions.create' => [fn (ManagementClient $m) => $m->permissions()->create(['name' => 'docs:read', 'is_default' => false]), 'POST', '/permissions', [], ['name' => 'docs:read', 'is_default' => false], ['id' => 'p1'], ['id' => 'p1']];
        yield 'permissions.update' => [fn (ManagementClient $m) => $m->permissions()->update('p1', ['is_active' => false]), 'PUT', '/permissions/p1', [], ['is_active' => false], ['id' => 'p1'], ['id' => 'p1']];
        yield 'permissions.delete' => [fn (ManagementClient $m) => $m->permissions()->delete('p1'), 'DELETE', '/permissions/p1', [], null, ['is_deleted' => true], true];

        // ---- directories
        yield 'directories.list' => [fn (ManagementClient $m) => $m->directories()->list($t, ['limit' => 10])->data, 'GET', '/tenants/t1/directories', ['limit' => '10'], null, ['directories' => [['id' => 'd1']]], [['id' => 'd1']]];
        yield 'directories.get' => [fn (ManagementClient $m) => $m->directories()->get($t, 'd1'), 'GET', '/tenants/t1/directories/d1', [], null, ['id' => 'd1'], ['id' => 'd1']];
        yield 'directories.listUsers' => [fn (ManagementClient $m) => $m->directories()->listUsers($t, 'd1')->data, 'GET', '/tenants/t1/directories/d1/users', [], null, ['users' => [['userName' => 'ada']]], [['userName' => 'ada']]];
        yield 'directories.getUser' => [fn (ManagementClient $m) => $m->directories()->getUser($t, 'd1', 'su1'), 'GET', '/tenants/t1/directories/d1/users/su1', [], null, ['id' => 'su1'], ['id' => 'su1']];
        yield 'directories.listGroups' => [fn (ManagementClient $m) => $m->directories()->listGroups($t, 'd1', ['cursor' => 'g'])->data, 'GET', '/tenants/t1/directories/d1/groups', ['cursor' => 'g'], null, ['groups' => [['displayName' => 'Eng']]], [['displayName' => 'Eng']]];
        yield 'directories.getGroup' => [fn (ManagementClient $m) => $m->directories()->getGroup($t, 'd1', 'g1'), 'GET', '/tenants/t1/directories/d1/groups/g1', [], null, ['id' => 'g1'], ['id' => 'g1']];

        // ---- admin portal
        yield 'adminPortal.createSession' => [fn (ManagementClient $m) => $m->adminPortal()->createSession($t, '2day'), 'POST', '/tenants/t1/admin-session', [], ['duration' => '2day'], ['admin_sso_portal_url' => 'https://x'], ['admin_sso_portal_url' => 'https://x']];
        yield 'adminPortal.getSession' => [fn (ManagementClient $m) => $m->adminPortal()->getSession($t), 'GET', '/tenants/t1/admin-session', [], null, ['expiry_time' => 'z'], ['expiry_time' => 'z']];
        yield 'adminPortal.revokeSession' => [fn (ManagementClient $m) => $m->adminPortal()->revokeSession($t), 'DELETE', '/tenants/t1/admin-session', [], null, ['success' => true], true];
        yield 'adminPortal.generateLink' => [fn (ManagementClient $m) => $m->adminPortal()->generateLink($t), 'GET', '/tenants/t1/portal/generate_link', [], null, ['admin_sso_portal_url' => 'https://y'], ['admin_sso_portal_url' => 'https://y']];

        // ---- webhooks
        yield 'webhooks.list' => [fn (ManagementClient $m) => $m->webhooks()->list(), 'GET', '/project/webhooks', [], null, ['webhooks' => [['id' => 'w1', 'secret' => 's']], 'next_cursor' => ''], [['id' => 'w1', 'secret' => 's']]];
        yield 'webhooks.create' => [fn (ManagementClient $m) => $m->webhooks()->create('https://app.test/hook', ['user.created']), 'POST', '/project/webhooks', [], ['url' => 'https://app.test/hook', 'events' => ['user.created']], ['id' => 'w1'], ['id' => 'w1']];
        yield 'webhooks.update' => [fn (ManagementClient $m) => $m->webhooks()->update('w1', 'https://app.test/h2', ['user.deleted'], 'active'), 'PUT', '/project/webhooks/w1', [], ['url' => 'https://app.test/h2', 'events' => ['user.deleted'], 'status' => 'active'], ['id' => 'w1'], ['id' => 'w1']];
        yield 'webhooks.delete' => [fn (ManagementClient $m) => $m->webhooks()->delete('w1'), 'DELETE', '/project/webhooks/w1', [], null, ['is_deleted' => true], true];
        yield 'webhooks.test' => [fn (ManagementClient $m) => $m->webhooks()->test('w1', 'user.created'), 'POST', '/project/webhooks/w1/test', [], ['event' => 'user.created'], ['success' => true], ['success' => true]];
        yield 'webhooks.test default' => [fn (ManagementClient $m) => $m->webhooks()->test('w1'), 'POST', '/project/webhooks/w1/test', [], [], ['success' => true], ['success' => true]];

        // ---- events
        yield 'events.list' => [fn (ManagementClient $m) => $m->events()->list([
            'event' => ['user.created', 'user.login'], 'tenant_id' => 't1', 'from' => new \DateTimeImmutable('2026-01-01T00:00:00Z'), 'to' => '2026-02-01T00:00:00Z', 'limit' => 100, 'status' => '',
        ])->data, 'GET', '/events', ['event' => ['user.created', 'user.login'], 'tenant_id' => 't1', 'from' => '2026-01-01T00:00:00+00:00', 'to' => '2026-02-01T00:00:00Z', 'limit' => '100'], null,
            ['events' => [['id' => 'e1']], 'next_cursor' => ''], [['id' => 'e1']]];
        yield 'events.get' => [fn (ManagementClient $m) => $m->events()->get('e1'), 'GET', '/events/e1', [], null, ['id' => 'e1'], ['id' => 'e1']];
    }

    /**
     * @param \Closure(ManagementClient): mixed $call
     * @param array<string, mixed>              $query
     * @param array<mixed>|null                 $body
     * @param array<mixed>                      $response
     */
    #[DataProvider('endpoints')]
    public function testEndpoint(\Closure $call, string $method, string $path, array $query, ?array $body, array $response, mixed $expected = null): void
    {
        $this->mock->append(self::token(), self::json($response));

        $result = $call($this->mgmt());

        self::assertCount(2, $this->history);
        $r = $this->request(1);
        self::assertSame($method, $r->getMethod());
        self::assertSame('/api/v1' . $path, $r->getUri()->getPath());
        self::assertSame(['client_id' => 'm2m_id'] + $query, self::query($r));
        self::assertSame('Bearer tok_1', $r->getHeaderLine('Authorization'));
        self::assertSame('application/json', $r->getHeaderLine('Accept'));
        if ($body === null) {
            self::assertSame('', (string) $r->getBody());
            self::assertFalse($r->hasHeader('Content-Type'));
        } else {
            self::assertSame('application/json', $r->getHeaderLine('Content-Type'), 'exact, without charset');
            self::assertSame($body, json_decode((string) $r->getBody(), true));
        }
        if (\func_num_args() >= 7) {
            self::assertEquals($expected, $result);
        }
    }

    public function testUsersUpdateMergesCurrentRecordBecausePutReplaces(): void
    {
        $this->mock->append(
            self::token(),
            self::json(['id' => 'u1', 'email' => 'a@b.co', 'first_name' => 'Ada', 'last_name' => 'L', 'user_metadata' => ['k' => 'v'], 'tenants' => [], 'created_at' => 'x']),
            self::json(['id' => 'u1', 'first_name' => 'Grace']),
        );

        $this->mgmt()->users()->update('u1', ['first_name' => 'Grace']);

        $put = $this->request(2);
        self::assertSame('PUT', $put->getMethod());
        self::assertSame('/api/v1/users/u1', $put->getUri()->getPath());
        self::assertSame(
            ['email' => 'a@b.co', 'first_name' => 'Grace', 'last_name' => 'L', 'user_metadata' => ['k' => 'v']],
            json_decode((string) $put->getBody(), true),
        );
    }

    public function testPathSegmentsAreRawUrlEncoded(): void
    {
        $this->mock->append(self::token(), self::json(['id' => 'x']), self::json(['id' => 'y']));
        $m = $this->mgmt();
        $m->users()->get('../admin?x=1#y');
        $m->directories()->getUser('t 1', 'd/1', 'ü');

        self::assertSame('/api/v1/users/..%2Fadmin%3Fx%3D1%23y', $this->request(1)->getUri()->getPath());
        self::assertSame('', self::query($this->request(1))['x'] ?? '');
        self::assertSame('/api/v1/tenants/t%201/directories/d%2F1/users/%C3%BC', $this->request(2)->getUri()->getPath());
    }

    public function testQueryValuesAreEncoded(): void
    {
        $this->mock->append(self::token(), self::json(['users' => []]));
        $this->mgmt()->users()->list(['search' => 'a&b=c d', 'email' => 'x+y@z.co']);
        $r = $this->request(1);
        self::assertSame(['client_id' => 'm2m_id', 'search' => 'a&b=c d', 'email' => 'x+y@z.co'], self::query($r));
        self::assertStringContainsString('search=a%26b%3Dc%20d', $r->getUri()->getQuery());
    }
}
