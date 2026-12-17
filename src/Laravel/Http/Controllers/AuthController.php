<?php

declare(strict_types=1);

namespace SSOJet\Laravel\Http\Controllers;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Log\LoggerInterface;
use SSOJet\Exception\SSOJetException;
use SSOJet\Laravel\SSOJetAuth;
use SSOJet\Oidc\Transaction;
use SSOJet\Support\ReturnTo;

final class AuthController
{
    /**
     * Query parameters the login route forwards to SSOJet's authorize
     * endpoint. Anything else on the login URL is ignored.
     */
    public const FORWARDED_LOGIN_PARAMS = ['connection_id', 'connection', 'organization', 'login_hint', 'prompt'];

    public function __construct(
        private readonly SSOJetAuth $auth,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** GET /auth/login?returnTo=/path[&connection_id=|connection=|organization=|login_hint=|prompt=] */
    public function login(Request $request): RedirectResponse
    {
        $returnTo = ReturnTo::sanitize($request->query('returnTo'), $this->home());
        $authRequest = $this->auth->client()->createAuthorizationRequest($returnTo, $this->forwardedParams($request));
        $request->session()->put(SSOJetAuth::TRANSACTION_KEY, $authRequest->transaction->toArray());

        return new RedirectResponse($authRequest->url);
    }

    /** GET /auth/callback */
    public function callback(Request $request): RedirectResponse|Response
    {
        // Single use: removed before anything else can fail.
        $stored = $request->session()->pull(SSOJetAuth::TRANSACTION_KEY);

        try {
            if (!\is_array($stored)) {
                throw new \SSOJet\Exception\CallbackException('No login in progress; it may have expired or cookies are blocked');
            }
            /** @var array<string, mixed> $query */
            $query = $request->query();
            $result = $this->auth->client()->handleCallback($query, Transaction::fromArray($stored));
        } catch (SSOJetException $e) {
            $this->logger->warning('SSOJet sign-in failed', ['exception' => $e::class, 'reason' => $e->getMessage()]);

            return new Response('Sign-in could not be completed. Please try again.', 400, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        // New session id and CSRF token at the privilege change: prevents session fixation.
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();
        $this->auth->store($result->claims, $result->tokens);

        return new RedirectResponse(ReturnTo::sanitize($result->returnTo, $this->home()));
    }

    /** POST /auth/logout[?returnTo=/path] */
    public function logout(Request $request): RedirectResponse
    {
        $home = ReturnTo::sanitize($request->input('returnTo'), $this->home());
        $idToken = $this->auth->tokens()?->idToken;
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $url = null;
        try {
            $url = $this->auth->client()->getLogoutUrl($idToken);
        } catch (SSOJetException $e) {
            $this->logger->warning('SSOJet logout URL unavailable', ['exception' => $e::class]);
        }

        return new RedirectResponse($url ?? $home);
    }

    /** @return array<string, string> */
    private function forwardedParams(Request $request): array
    {
        $params = [];
        foreach (self::FORWARDED_LOGIN_PARAMS as $name) {
            $value = $request->query($name);
            if (\is_string($value) && $value !== '') {
                $params[$name] = $value;
            }
        }

        return $params;
    }

    private function home(): string
    {
        return ReturnTo::sanitize($this->config->get('ssojet.home', '/'));
    }
}
