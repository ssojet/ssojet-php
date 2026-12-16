<?php

declare(strict_types=1);

namespace SSOJet\Laravel;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Session\Session;
use SSOJet\Exception\SSOJetException;
use SSOJet\Management\ManagementClient;
use SSOJet\Oidc\TokenSet;
use SSOJet\SSOJetClient;

/**
 * The signed-in SSOJet user, kept in the Laravel session.
 *
 * Available as the `SSOJet` facade: `SSOJet::user()`, `SSOJet::check()`, `SSOJet::accessToken()`.
 */
class SSOJetAuth
{
    public const SESSION_KEY = 'ssojet.session';
    public const TRANSACTION_KEY = 'ssojet.transaction';

    public function __construct(private readonly Application $app)
    {
    }

    public function client(): SSOJetClient
    {
        return $this->app->make(SSOJetClient::class);
    }

    public function management(): ManagementClient
    {
        return $this->app->make(ManagementClient::class);
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    /**
     * The verified ID token claims of the signed-in user, or null.
     *
     * @return array<string, mixed>|null
     */
    public function user(): ?array
    {
        $data = $this->session()->get(self::SESSION_KEY);
        if (!\is_array($data) || !\is_array($data['claims'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> */
        return $data['claims'];
    }

    public function tokens(): ?TokenSet
    {
        $data = $this->session()->get(self::SESSION_KEY);
        if (!\is_array($data) || !\is_array($data['tokens'] ?? null)) {
            return null;
        }

        return TokenSet::fromArray($data['tokens']);
    }

    /**
     * A current access token, refreshed when it has expired; null when signed out
     * or when the token cannot be refreshed (the user is then signed out).
     */
    public function accessToken(): ?string
    {
        return $this->ensureFreshTokens()?->accessToken;
    }

    /** @param array<string, mixed> $claims */
    public function store(array $claims, TokenSet $tokens): void
    {
        $this->session()->put(self::SESSION_KEY, ['claims' => $claims, 'tokens' => $tokens->toArray()]);
    }

    public function forget(): void
    {
        $this->session()->forget(self::SESSION_KEY);
    }

    /** @internal used by the middleware */
    public function ensureFreshTokens(): ?TokenSet
    {
        $tokens = $this->tokens();
        $user = $this->user();
        if ($tokens === null || $user === null) {
            return null;
        }
        if (!$tokens->isExpired(time())) {
            return $tokens;
        }
        if ($this->app->make(Config::class)->get('ssojet.refresh_tokens', true) !== true || $tokens->refreshToken === null) {
            $this->forget();

            return null;
        }
        try {
            $fresh = $this->client()->refreshTokens($tokens->refreshToken);
        } catch (SSOJetException) {
            $this->forget();

            return null;
        }
        $this->store($user, new TokenSet(
            $fresh->accessToken,
            $fresh->expiresAt,
            $fresh->refreshToken,
            $fresh->idToken ?? $tokens->idToken,
            $fresh->tokenType,
            $fresh->scope,
        ));

        return $this->tokens();
    }

    private function session(): Session
    {
        return $this->app->make(Session::class);
    }
}
