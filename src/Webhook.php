<?php

declare(strict_types=1);

namespace SSOJet;

use SSOJet\Exception\WebhookVerificationException;

/**
 * Verifies SSOJet webhook deliveries (Standard Webhooks format).
 *
 * SSOJet signs `"{webhook-id}.{webhook-timestamp}.{raw body}"` with
 * HMAC-SHA256, keyed with the webhook's secret string exactly as shown in the
 * dashboard (it is not base64-decoded), and sends
 * `webhook-signature: v1,<base64 signature>` (several space-separated
 * signatures are allowed during secret rotation).
 *
 * The legacy `ssojet-signature` header is deliberately not accepted: it signs
 * the body alone, without a timestamp, so it cannot stop replays.
 */
final class Webhook
{
    /**
     * Verifies a delivery and returns the decoded JSON payload.
     *
     * @param string                                 $payload   the raw request body, byte for byte (do not re-encode parsed JSON)
     * @param array<string, string|list<string>>     $headers   request headers; names are matched case-insensitively
     * @param string                                 $secret    the webhook's signing secret
     * @param int                                    $tolerance maximum age (and future skew) of the timestamp, seconds
     * @param int|null                               $now       current Unix time; for tests
     *
     * @throws WebhookVerificationException
     *
     * @return array<mixed>
     */
    public static function verify(string $payload, array $headers, string $secret, int $tolerance = 300, ?int $now = null): array
    {
        if ($secret === '') {
            throw new WebhookVerificationException('The webhook secret is empty');
        }
        if ($tolerance < 0) {
            throw new WebhookVerificationException('The tolerance must not be negative');
        }

        $normalized = [];
        foreach ($headers as $name => $value) {
            if (\is_array($value)) {
                $value = implode(' ', $value);
            }
            $normalized[strtolower((string) $name)] = (string) $value;
        }

        $id = $normalized['webhook-id'] ?? '';
        $timestamp = $normalized['webhook-timestamp'] ?? '';
        $signatures = $normalized['webhook-signature'] ?? '';
        if ($id === '' || $timestamp === '' || $signatures === '') {
            throw new WebhookVerificationException('Missing webhook-id, webhook-timestamp or webhook-signature header');
        }
        if (preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            throw new WebhookVerificationException('Invalid webhook-timestamp header');
        }

        $now ??= time();
        $ts = (int) $timestamp;
        if ($ts < $now - $tolerance) {
            throw new WebhookVerificationException('Webhook timestamp is too old');
        }
        if ($ts > $now + $tolerance) {
            throw new WebhookVerificationException('Webhook timestamp is too far in the future');
        }

        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $payload, $secret, true));

        $valid = false;
        foreach (preg_split('/\s+/', trim($signatures)) ?: [] as $entry) {
            $parts = explode(',', $entry, 2);
            if (\count($parts) !== 2 || $parts[0] !== 'v1') {
                continue; // Other versions are ignored, not failed.
            }
            // Keep comparing so timing does not reveal which entry matched.
            $valid = hash_equals($expected, $parts[1]) || $valid;
        }
        if (!$valid) {
            throw new WebhookVerificationException('No valid webhook signature');
        }

        try {
            $data = json_decode($payload, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new WebhookVerificationException('Webhook payload is not valid JSON', 0, $e);
        }
        if (!\is_array($data)) {
            throw new WebhookVerificationException('Webhook payload is not a JSON object');
        }

        return $data;
    }

    /**
     * Computes the `webhook-signature` value for a payload. Useful in tests.
     */
    public static function sign(string $payload, string $id, int $timestamp, string $secret): string
    {
        return 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $payload, $secret, true));
    }
}
