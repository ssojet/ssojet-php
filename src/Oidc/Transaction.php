<?php

declare(strict_types=1);

namespace SSOJet\Oidc;

use SSOJet\Exception\CallbackException;

/**
 * One login attempt: the secrets that must survive the round trip to SSOJet.
 *
 * Store it server-side (the PHP or framework session) between
 * {@see \SSOJet\SSOJetClient::createAuthorizationRequest()} and
 * {@see \SSOJet\SSOJetClient::handleCallback()}. Never put it in a URL, and
 * use it only once.
 */
final class Transaction
{
    public function __construct(
        public readonly string $state,
        public readonly string $nonce,
        public readonly string $codeVerifier,
        public readonly string $redirectUri,
        public readonly string $returnTo,
        public readonly int $createdAt,
    ) {
    }

    /** @return array{state: string, nonce: string, code_verifier: string, redirect_uri: string, return_to: string, created_at: int} */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'nonce' => $this->nonce,
            'code_verifier' => $this->codeVerifier,
            'redirect_uri' => $this->redirectUri,
            'return_to' => $this->returnTo,
            'created_at' => $this->createdAt,
        ];
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        foreach (['state', 'nonce', 'code_verifier', 'redirect_uri', 'return_to'] as $k) {
            if (!isset($data[$k]) || !\is_string($data[$k]) || $data[$k] === '') {
                throw new CallbackException('The stored login transaction is invalid');
            }
        }
        if (!isset($data['created_at']) || !\is_int($data['created_at'])) {
            throw new CallbackException('The stored login transaction is invalid');
        }

        /** @var array{state: string, nonce: string, code_verifier: string, redirect_uri: string, return_to: string, created_at: int} $data */
        return new self($data['state'], $data['nonce'], $data['code_verifier'], $data['redirect_uri'], $data['return_to'], $data['created_at']);
    }
}
