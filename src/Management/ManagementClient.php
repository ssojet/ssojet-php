<?php

declare(strict_types=1);

namespace SSOJet\Management;

use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\SimpleCache\CacheInterface;
use SSOJet\Http\HttpTransport;
use SSOJet\Http\RealSleeper;
use SSOJet\Http\RetryPolicy;
use SSOJet\Http\Sleeper;
use SSOJet\Management\Resources\AdminPortal;
use SSOJet\Management\Resources\Directories;
use SSOJet\Management\Resources\Events;
use SSOJet\Management\Resources\Invitations;
use SSOJet\Management\Resources\Members;
use SSOJet\Management\Resources\Permissions;
use SSOJet\Management\Resources\Roles;
use SSOJet\Management\Resources\Tenants;
use SSOJet\Management\Resources\Users;
use SSOJet\Management\Resources\Webhooks;
use SSOJet\Support\Cache;
use SSOJet\Support\SystemClock;

/**
 * The SSOJet Management API.
 *
 * Server-side only: it holds a client secret and a token that can act on
 * every tenant in the environment. Before acting for a signed-in user, check
 * that they may manage the tenant in question.
 *
 * Pass a PSR-16 cache to share the access token between requests; it is then
 * stored in that cache, so the cache must be private to your application.
 */
final class ManagementClient
{
    public readonly ManagementConfig $config;
    private readonly ApiRequester $api;

    /** @var array<class-string, object> */
    private array $resources = [];

    /**
     * @param array<string, mixed>|ManagementConfig $config see {@see ManagementConfig}
     */
    public function __construct(
        array|ManagementConfig $config,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?CacheInterface $cache = null,
        ?ClockInterface $clock = null,
        ?RetryPolicy $retryPolicy = null,
        ?Sleeper $sleeper = null,
    ) {
        $this->config = $config instanceof ManagementConfig ? $config : ManagementConfig::fromArray($config);
        $clock ??= new SystemClock();
        $http = new HttpTransport($httpClient, $requestFactory, $streamFactory, $retryPolicy ?? new RetryPolicy(), $sleeper ?? new RealSleeper(), $clock);
        $this->api = new ApiRequester($http, new Cache($cache, $clock), $this->config);
    }

    public function users(): Users
    {
        return $this->resource(Users::class);
    }

    public function tenants(): Tenants
    {
        return $this->resource(Tenants::class);
    }

    public function members(): Members
    {
        return $this->resource(Members::class);
    }

    public function invitations(): Invitations
    {
        return $this->resource(Invitations::class);
    }

    public function roles(): Roles
    {
        return $this->resource(Roles::class);
    }

    public function permissions(): Permissions
    {
        return $this->resource(Permissions::class);
    }

    public function directories(): Directories
    {
        return $this->resource(Directories::class);
    }

    public function adminPortal(): AdminPortal
    {
        return $this->resource(AdminPortal::class);
    }

    public function webhooks(): Webhooks
    {
        return $this->resource(Webhooks::class);
    }

    public function events(): Events
    {
        return $this->resource(Events::class);
    }

    /**
     * @template T of Resources\Resource
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function resource(string $class): object
    {
        $resource = $this->resources[$class] ??= new $class($this->api);
        \assert($resource instanceof $class);

        return $resource;
    }
}
