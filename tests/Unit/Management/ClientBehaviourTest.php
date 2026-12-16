<?php

declare(strict_types=1);

namespace SSOJet\Tests\Unit\Management;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use SSOJet\Exception\ApiException;
use SSOJet\Exception\AuthenticationException;
use SSOJet\Exception\AuthorizationException;
use SSOJet\Exception\BadRequestException;
use SSOJet\Exception\ConfigurationException;
use SSOJet\Exception\ConflictException;
use SSOJet\Exception\NotFoundException;
use SSOJet\Exception\RateLimitException;
use SSOJet\Exception\ServerException;
use SSOJet\Management\ApiRequester;
use SSOJet\Management\ManagementClient;
use SSOJet\Tests\Support\ArrayCache;

final class ClientBehaviourTest extends ManagementTestCase
{
    // ---------------------------------------------------------------- token

    public function testTokenRequestShape(): void
    {
        $this->mock->append(self::token(), self::json(['id' => 'x']));
        $this->mgmt()->tenants()->get('t1');

        $r = $this->request(0);
        self::assertSame('POST', $r->getMethod());
        self::assertSame(self::API . '/oauth2/token', (string) $r->getUri());
        self::assertSame('application/json', $r->getHeaderLine('Content-Type'));
        self::assertSame(
            ['grant_type' => 'client_credentials', 'client_id' => 'm2m_id', 'client_secret' => 'm2m_secret', 'scope' => 'sys_owner'],
            json_decode((string) $r->getBody(), true),
        );
    }

    public function testTokenIsReusedUntilShortlyBeforeExpiry(): void
    {
        $this->mock->append(self::token('tok_1', 600), self::json([]), self::json([]), self::token('tok_2', 600), self::json([]));
        $m = $this->mgmt();
        $m->tenants()->get('a');
        $this->clock->advance(539); // 61s left: still outside the 60s margin
        $m->tenants()->get('b');
        $this->clock->advance(1); // 60s left: renew early
        $m->tenants()->get('c');

        self::assertCount(5, $this->history);
        self::assertSame('Bearer tok_1', $this->request(2)->getHeaderLine('Authorization'));
        self::assertStringEndsWith('/oauth2/token', $this->request(3)->getUri()->getPath());
        self::assertSame('Bearer tok_2', $this->request(4)->getHeaderLine('Authorization'));
    }

    public function testTokenIsSharedThroughPsr16Cache(): void
    {
        $cache = new ArrayCache();
        $this->mock->append(self::token('tok_1', 600), self::json([]), self::json([]));
        $this->mgmt($cache)->tenants()->get('a');
        $this->mgmt($cache)->tenants()->get('b');

        self::assertCount(3, $this->history, 'second client reused the cached token');
        self::assertSame('Bearer tok_1', $this->request(2)->getHeaderLine('Authorization'));
        self::assertContains(600, $cache->ttls);
    }

    public function testExpiredCachedTokenIsNotUsed(): void
    {
        $cache = new ArrayCache();
        $this->mock->append(self::token('tok_1', 120), self::json([]), self::token('tok_2'), self::json([]));
        $this->mgmt($cache)->tenants()->get('a');
        $this->clock->advance(61);
        $this->mgmt($cache)->tenants()->get('b');

        self::assertSame('Bearer tok_2', $this->request(3)->getHeaderLine('Authorization'));
    }

    public function testRejectedTokenIsRenewedOnceAndRequestRetried(): void
    {
        $this->mock->append(
            self::token('tok_1'),
            self::json(['error' => 'invalid_access_token', 'error_code' => 2001], 401),
            self::token('tok_2'),
            self::json(['id' => 't1']),
        );
        self::assertSame(['id' => 't1'], $this->mgmt()->tenants()->get('t1'));
        self::assertSame('Bearer tok_2', $this->request(3)->getHeaderLine('Authorization'));
    }

    public function testRenewalHappensOnlyOnce(): void
    {
        $this->mock->append(
            self::token('tok_1'),
            self::json(['error' => 'invalid_access_token', 'error_code' => 2001], 401),
            self::token('tok_2'),
            self::json(['error' => 'invalid_access_token', 'error_code' => 2001], 401),
        );
        $this->expectException(AuthenticationException::class);
        $this->mgmt()->tenants()->get('t1');
    }

    public function testInsufficientPermissionIsNotRenewed(): void
    {
        $this->mock->append(self::token(), self::json(['error' => 'insufficient_permissions', 'error_code' => 818, 'error_description' => 'read-only token'], 401));
        try {
            $this->mgmt()->tenants()->delete('t1');
            self::fail('expected exception');
        } catch (AuthenticationException $e) {
            self::assertSame(818, $e->errorCode);
            self::assertSame('insufficient_permissions', $e->errorKey);
            self::assertSame('DELETE /tenants/t1 failed with HTTP 401: read-only token', $e->getMessage());
        }
        self::assertCount(2, $this->history);
    }

    public function testTokenFailureIsTypedAndSecretFree(): void
    {
        $this->mock->append(self::json(['error' => 'invalid_client', 'error_code' => 1001, 'error_description' => 'bad credentials'], 401));
        try {
            $this->mgmt()->tenants()->get('t1');
            self::fail('expected exception');
        } catch (AuthenticationException $e) {
            self::assertStringStartsWith('Management token request failed with HTTP 401', $e->getMessage());
            self::assertStringNotContainsString('m2m_secret', $e->getMessage());
        }
    }

    public function testTokenResponseWithoutAccessToken(): void
    {
        $this->mock->append(self::json(['token_type' => 'Bearer']));
        $this->expectExceptionObject(new ApiException('Management token response had no access_token', 200));
        $this->mgmt()->tenants()->get('t1');
    }

    public function testTokenWithoutExpiresInDefaultsToAnHour(): void
    {
        $this->mock->append(self::json(['access_token' => 'tok']), self::json([]), self::json([]));
        $m = $this->mgmt();
        $m->tenants()->get('a');
        $this->clock->advance(3000);
        $m->tenants()->get('b');
        self::assertCount(3, $this->history);
    }

    // ---------------------------------------------------------------- pagination

    public function testIterateWalksAllPagesAndStopsOnEmptyCursor(): void
    {
        $this->mock->append(
            self::token(),
            self::json(['users' => [['id' => '1'], ['id' => '2']], 'next_cursor' => 'c1']),
            self::json(['users' => [['id' => '3']], 'next_cursor' => 'c2']),
            self::json(['users' => [], 'next_cursor' => '']),
        );
        $ids = array_map(static fn (array $u) => $u['id'], iterator_to_array($this->mgmt()->users()->iterate(['limit' => 2]), false));

        self::assertSame(['1', '2', '3'], $ids);
        self::assertCount(4, $this->history);
        self::assertSame(['client_id' => 'm2m_id', 'limit' => '2'], self::query($this->request(1)));
        self::assertSame(['client_id' => 'm2m_id', 'cursor' => 'c1', 'limit' => '2'], self::query($this->request(2)));
        self::assertSame(['client_id' => 'm2m_id', 'cursor' => 'c2', 'limit' => '2'], self::query($this->request(3)));
    }

    public function testIterateStopsOnEmptyPageEvenWithCursor(): void
    {
        $this->mock->append(
            self::token(),
            self::json(['tenants' => [['id' => 'a']], 'next_cursor' => 'c1']),
            self::json(['tenants' => [], 'next_cursor' => 'c2']),
        );
        self::assertCount(1, iterator_to_array($this->mgmt()->tenants()->iterate(), false));
        self::assertCount(3, $this->history);
    }

    public function testIterateStopsOnMissingCursor(): void
    {
        $this->mock->append(self::token(), self::json(['roles' => [['id' => 'r']]]));
        self::assertCount(1, iterator_to_array($this->mgmt()->roles()->iterate(), false));
    }

    public function testIterateStopsOnRepeatedCursor(): void
    {
        $this->mock->append(
            self::token(),
            self::json(['permissions' => [['id' => 'a']], 'next_cursor' => 'same']),
            self::json(['permissions' => [['id' => 'b']], 'next_cursor' => 'same']),
        );
        self::assertCount(2, iterator_to_array($this->mgmt()->permissions()->iterate(), false));
    }

    public function testIterateIsLazy(): void
    {
        $this->mock->append(self::token(), self::json(['events' => [['id' => 'a'], ['id' => 'b']], 'next_cursor' => 'n']));
        foreach ($this->mgmt()->events()->iterate(['limit' => 2]) as $event) {
            break;
        }
        self::assertCount(2, $this->history, 'only the first page was fetched');
    }

    /** @return iterable<string, array{\Closure(ManagementClient): \Generator<int, array<string, mixed>>, string, string}> */
    public static function iterators(): iterable
    {
        yield 'members' => [fn (ManagementClient $m) => $m->members()->iterate('t1'), '/tenants/t1/users/list', 'users'];
        yield 'invitations' => [fn (ManagementClient $m) => $m->invitations()->iterate('t1'), '/tenants/t1/invitations', 'invitation'];
        yield 'directory users' => [fn (ManagementClient $m) => $m->directories()->iterateUsers('t1', 'd1'), '/tenants/t1/directories/d1/users', 'users'];
        yield 'directory groups' => [fn (ManagementClient $m) => $m->directories()->iterateGroups('t1', 'd1'), '/tenants/t1/directories/d1/groups', 'groups'];
        yield 'roles' => [fn (ManagementClient $m) => $m->roles()->iterate(), '/roles', 'roles'];
        yield 'events' => [fn (ManagementClient $m) => $m->events()->iterate(['cursor' => 'start']), '/events', 'events'];
    }

    /** @param \Closure(ManagementClient): \Generator<int, array<string, mixed>> $iterate */
    #[DataProvider('iterators')]
    public function testEveryIteratorFollowsCursors(\Closure $iterate, string $path, string $key): void
    {
        $this->mock->append(
            self::token(),
            self::json([$key => [['id' => 1]], 'next_cursor' => 'n1']),
            self::json([$key => [], 'next_cursor' => '']),
        );
        self::assertCount(1, iterator_to_array($iterate($this->mgmt()), false));
        self::assertSame('/api/v1' . $path, $this->request(2)->getUri()->getPath());
        self::assertSame('n1', self::query($this->request(2))['cursor']);
    }

    public function testPageIsIterableAndCountable(): void
    {
        $this->mock->append(self::token(), self::json(['users' => [['id' => 'a'], 'junk', ['id' => 'b']], 'next_cursor' => '']));
        $page = $this->mgmt()->users()->list();
        self::assertCount(2, $page);
        self::assertFalse($page->hasMore());
        self::assertSame([['id' => 'a'], ['id' => 'b']], iterator_to_array($page));
    }

    // ---------------------------------------------------------------- retries

    public function testRateLimitAsSsojet401IsRetriedWithBackoff(): void
    {
        $this->mock->append(
            self::token(),
            self::json(['error' => 'rate_limit_exceeded', 'error_code' => 1030], 401),
            self::json(['id' => 't1']),
        );
        self::assertSame(['id' => 't1'], $this->mgmt()->tenants()->get('t1'));
        self::assertCount(1, $this->sleeper->sleeps);
    }

    public function testRateLimitExhaustedThrowsRateLimitException(): void
    {
        $this->mock->append(
            self::token(),
            new Response(429, ['Retry-After' => '2']),
            new Response(429, ['Retry-After' => '2']),
            new Response(429, ['Retry-After' => '2', 'X-Request-Id' => 'req_9']),
        );
        try {
            $this->mgmt()->tenants()->create(['name' => 'a', 'domains' => ['a.com']]);
            self::fail('expected exception');
        } catch (RateLimitException $e) {
            self::assertSame(429, $e->statusCode);
            self::assertSame(2, $e->retryAfter);
            self::assertSame('req_9', $e->requestId);
        }
        self::assertSame([2.0, 2.0], $this->sleeper->sleeps);
    }

    public function testServerErrorRetriedForGet(): void
    {
        $this->mock->append(self::token(), new Response(502), new Response(503), self::json(['id' => 'x']));
        self::assertSame(['id' => 'x'], $this->mgmt()->users()->get('x'));
    }

    public function testServerErrorNotRetriedForPost(): void
    {
        $this->mock->append(self::token(), self::json(['error' => 'internal'], 500));
        $this->expectException(ServerException::class);
        $this->mgmt()->users()->create(['email' => 'a@b.co']);
    }

    // ---------------------------------------------------------------- errors

    /** @return iterable<array{int, class-string<ApiException>}> */
    public static function statuses(): iterable
    {
        yield [400, BadRequestException::class];
        yield [422, BadRequestException::class];
        yield [403, AuthorizationException::class];
        yield [404, NotFoundException::class];
        yield [409, ConflictException::class];
        yield [418, ApiException::class];
        yield [500, ServerException::class];
    }

    /** @param class-string<ApiException> $class */
    #[DataProvider('statuses')]
    public function testErrorMapping(int $status, string $class): void
    {
        $this->mock->append(self::token(), self::json(['error' => 'some_error', 'error_code' => 801, 'error_description' => "line1\nline2"], $status));
        try {
            $this->mgmt(retries: 0)->roles()->get('r1');
            self::fail('expected exception');
        } catch (ApiException $e) {
            self::assertSame($class, $e::class);
            self::assertSame($status, $e->statusCode);
            self::assertSame($status, $e->getCode());
            self::assertSame('some_error', $e->errorKey);
            self::assertSame(801, $e->errorCode);
            self::assertSame("GET /roles/r1 failed with HTTP $status: line1 line2", $e->getMessage());
        }
    }

    public function testLastOwnerPlainTextConflict(): void
    {
        $this->mock->append(self::token(), new Response(409, ['Content-Type' => 'text/plain'], 'cannot remove the last owner'));
        try {
            $this->mgmt()->members()->remove('t1', ['u1']);
            self::fail('expected exception');
        } catch (ConflictException $e) {
            self::assertStringEndsWith(': cannot remove the last owner', $e->getMessage());
        }
    }

    public function testLongErrorsAreTruncatedAndNeverEchoTheRequest(): void
    {
        $this->mock->append(self::token(), self::json(['error_description' => str_repeat('x', 1000)], 400));
        try {
            $this->mgmt()->users()->create(['email' => 'secret-person@b.co']);
            self::fail('expected exception');
        } catch (BadRequestException $e) {
            self::assertLessThan(400, \strlen($e->getMessage()));
            self::assertStringNotContainsString('secret-person', $e->getMessage());
            self::assertStringNotContainsString('tok_1', $e->getMessage());
        }
    }

    public function testErrorWithoutBody(): void
    {
        $this->mock->append(self::token(), new Response(404));
        $this->expectExceptionObject(new NotFoundException('GET /events/e1 failed with HTTP 404', 404));
        $this->mgmt()->events()->get('e1');
    }

    // ---------------------------------------------------------------- validation

    /** @return iterable<string, array{\Closure(ManagementClient): mixed}> */
    public static function invalidCalls(): iterable
    {
        yield 'empty id' => [fn (ManagementClient $m) => $m->users()->get('')];
        yield 'user without email' => [fn (ManagementClient $m) => $m->users()->create(['first_name' => 'x'])];
        yield 'tenant without name' => [fn (ManagementClient $m) => $m->tenants()->create(['domains' => ['a.com']])];
        yield 'tenant without domains' => [fn (ManagementClient $m) => $m->tenants()->create(['name' => 'a'])];
        yield 'no user ids' => [fn (ManagementClient $m) => $m->members()->add('t1', [])];
        yield 'blank user id' => [fn (ManagementClient $m) => $m->members()->remove('t1', [''])];
        yield 'invitee email' => [fn (ManagementClient $m) => $m->invitations()->invite('t1', ['email' => ''], ['email' => 'a@b.co'], ['r'])];
        yield 'invite option typo' => [fn (ManagementClient $m) => $m->invitations()->invite('t1', ['email' => 'x@b.co'], ['email' => 'a@b.co'], ['r'], ['send_email' => true])];
        yield 'no roles' => [fn (ManagementClient $m) => $m->invitations()->invite('t1', ['email' => 'x@b.co'], ['email' => 'a@b.co'], [])];
        yield 'bad invitation status' => [fn (ManagementClient $m) => $m->invitations()->list('t1', ['status' => 'all'])];
        yield 'unknown list param' => [fn (ManagementClient $m) => $m->users()->list(['page' => 2])];
        yield 'role without name' => [fn (ManagementClient $m) => $m->roles()->create([])];
        yield 'empty role id' => [fn (ManagementClient $m) => $m->roles()->assignPermissions('', ['p'])];
        yield 'permission without name' => [fn (ManagementClient $m) => $m->permissions()->create(['description' => 'x'])];
        yield 'portal minutes' => [fn (ManagementClient $m) => $m->adminPortal()->createSession('t1', '30m')];
        yield 'webhook url' => [fn (ManagementClient $m) => $m->webhooks()->create('ftp://x', ['user.created'])];
        yield 'webhook events' => [fn (ManagementClient $m) => $m->webhooks()->create('https://x.test', [])];
        yield 'assign roles empty tenant' => [fn (ManagementClient $m) => $m->users()->assignRoles('u1', '', ['r'])];
        yield 'bad query value' => [fn (ManagementClient $m) => $m->events()->list(['event' => [['nested']]])];
    }

    /** @param \Closure(ManagementClient): mixed $call */
    #[DataProvider('invalidCalls')]
    public function testInvalidArgumentsFailBeforeAnyRequest(\Closure $call): void
    {
        try {
            $call($this->mgmt());
            self::fail('expected exception');
        } catch (ConfigurationException) {
        }
        self::assertSame([], $this->history);
    }

    public function testBuildQuery(): void
    {
        self::assertSame('a=1&b=true&b=false&d=x%20y', ApiRequester::buildQuery(['a' => 1, 'b' => [true, false], 'c' => null, 'd' => 'x y', 'e' => '']));
    }

    public function testResourcesAreMemoised(): void
    {
        $m = $this->mgmt();
        self::assertSame($m->users(), $m->users());
    }
}
