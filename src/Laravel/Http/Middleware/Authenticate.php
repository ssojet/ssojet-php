<?php

declare(strict_types=1);

namespace SSOJet\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use SSOJet\Laravel\SSOJetAuth;
use Symfony\Component\HttpFoundation\Response;

/**
 * `ssojet.auth`: lets signed-in users through and sends everyone else to the
 * login route (JSON requests get a 401). Expired access tokens are refreshed;
 * if that fails the user is signed out.
 *
 * The verified claims are available as `$request->attributes->get('ssojet_user')`.
 */
final class Authenticate
{
    public function __construct(private readonly SSOJetAuth $auth)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->auth->ensureFreshTokens() === null) {
            if ($request->expectsJson()) {
                return new \Illuminate\Http\JsonResponse(['message' => 'Unauthenticated.'], 401);
            }
            $returnTo = $request->getRequestUri();

            return redirect()->route('ssojet.login', $request->isMethod('GET') ? ['return_to' => $returnTo] : []);
        }
        $request->attributes->set('ssojet_user', $this->auth->user());

        /** @var Response */
        return $next($request);
    }
}
