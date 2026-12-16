<?php

declare(strict_types=1);

namespace SSOJet\Management\Resources;

use SSOJet\Exception\ConfigurationException;
use SSOJet\Management\ApiRequester;
use SSOJet\Management\Page;

/**
 * Invitations to join a tenant.
 *
 * The `invitation_url` in a created or resent invitation contains a secret:
 * anyone holding it can join the tenant. Do not log it.
 */
final class Invitations extends Resource
{
    public const STATUSES = ['pending', 'accepted', 'expired', 'revoked'];

    /**
     * @param array{email: string, first_name?: string, last_name?: string} $invitee
     * @param array{email: string, first_name?: string, last_name?: string} $inviter shown in the email
     * @param list<string>                                                  $roleIds
     * @param array{expire_in_minutes?: int, send_invitation_email?: bool} $options  send_invitation_email defaults to true here
     *
     * @return array<string, mixed>
     */
    public function invite(string $tenantId, array $invitee, array $inviter, array $roleIds, array $options = []): array
    {
        foreach (['invitee' => $invitee, 'inviter' => $inviter] as $name => $person) {
            if (!isset($person['email']) || !\is_string($person['email']) || trim($person['email']) === '') {
                throw new ConfigurationException($name . '.email is required');
            }
        }
        $options = self::only($options, ['expire_in_minutes', 'send_invitation_email']);

        return $this->api->request('POST', ApiRequester::path('/tenants/%s/invitations', $tenantId), [], [
            'invitee' => $invitee,
            'inviter' => $inviter,
            'role_ids' => self::ids($roleIds, 'roleIds'),
            'expire_in_minutes' => $options['expire_in_minutes'] ?? null,
            'send_invitation_email' => $options['send_invitation_email'] ?? true,
        ]);
    }

    /**
     * @param array{status?: string, limit?: int, cursor?: string|null} $params status defaults to `pending`
     */
    public function list(string $tenantId, array $params = []): Page
    {
        $params = self::only($params, ['status', 'limit', 'cursor']);
        $params['status'] ??= 'pending';
        if (!\in_array($params['status'], self::STATUSES, true)) {
            throw new ConfigurationException('status must be one of: ' . implode(', ', self::STATUSES));
        }

        // The API names the list key in the singular.
        return self::page($this->api->request('GET', ApiRequester::path('/tenants/%s/invitations', $tenantId), $params), 'invitation', 'invitations');
    }

    /**
     * @param array{status?: string, limit?: int} $params
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterate(string $tenantId, array $params = []): \Generator
    {
        return self::paginate(fn (?string $c) => $this->list($tenantId, ['cursor' => $c] + $params), $params['cursor'] ?? null);
    }

    /**
     * Sends the email again with a new link; the old link stops working.
     *
     * @return array<string, mixed>
     */
    public function resend(string $tenantId, string $invitationId): array
    {
        return $this->api->request('POST', ApiRequester::path('/tenants/%s/invitations/resend', $tenantId), [], [
            'invitation_id' => self::ids([$invitationId], 'invitationId')[0],
        ]);
    }

    public function revoke(string $tenantId, string $invitationId): bool
    {
        return self::flag($this->api->request('DELETE', ApiRequester::path('/tenants/%s/invitations', $tenantId), [
            'invitation_id' => self::ids([$invitationId], 'invitationId')[0],
        ]), 'is_deleted');
    }

    /**
     * Accepts an invitation on the invitee's behalf, using the id and token from the invitation link.
     *
     * @return array<string, mixed>
     */
    public function accept(string $tenantId, string $invitationId, #[\SensitiveParameter] string $invitationToken): array
    {
        return $this->api->request('POST', ApiRequester::path('/tenants/%s/invitations/accept', $tenantId), [], [
            'invitation_id' => self::ids([$invitationId], 'invitationId')[0],
            'invitation_token' => self::ids([$invitationToken], 'invitationToken')[0],
        ]);
    }
}
