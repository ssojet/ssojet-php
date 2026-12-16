<?php

declare(strict_types=1);

namespace SSOJet\Management\Resources;

use SSOJet\Exception\ConfigurationException;
use SSOJet\Management\ApiRequester;

/**
 * Self-serve admin portal sessions, which let a tenant's IT admin configure
 * their own SSO and SCIM. The returned `admin_sso_portal_url` is a bearer
 * link: send it only to that admin.
 */
final class AdminPortal extends Resource
{
    /**
     * @param string $duration a number followed by `hour`, `day` or `week`, e.g. `1hour`, `2day`.
     *                         Checked here because the API silently turns any other unit into 10 minutes.
     *
     * @return array<string, mixed> `admin_sso_portal_url`, `admin_session_token`, `expiry_time`
     */
    public function createSession(string $tenantId, string $duration = '1hour'): array
    {
        if (preg_match('/^[1-9]\d{0,3}(hour|day|week)$/', $duration) !== 1) {
            throw new ConfigurationException('duration must look like "1hour", "2day" or "1week"');
        }

        return $this->api->request('POST', ApiRequester::path('/tenants/%s/admin-session', $tenantId), [], ['duration' => $duration]);
    }

    /** @return array<string, mixed> */
    public function getSession(string $tenantId): array
    {
        return $this->api->request('GET', ApiRequester::path('/tenants/%s/admin-session', $tenantId));
    }

    public function revokeSession(string $tenantId): bool
    {
        return self::flag($this->api->request('DELETE', ApiRequester::path('/tenants/%s/admin-session', $tenantId)), 'success');
    }

    /**
     * A portal link valid for one hour.
     *
     * @return array<string, mixed>
     */
    public function generateLink(string $tenantId): array
    {
        return $this->api->request('GET', ApiRequester::path('/tenants/%s/portal/generate_link', $tenantId));
    }
}
