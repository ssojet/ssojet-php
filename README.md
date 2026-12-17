# SSOJet PHP SDK

The official PHP SDK for [SSOJet](https://ssojet.com): enterprise SSO (SAML,
OIDC) and SCIM for your application.

- **Login:** OpenID Connect authorization code flow with PKCE, verified ID tokens, refresh, userinfo.
- **Management API:** users, tenants, members, invitations, roles, permissions, directories, admin portal, webhooks, events.
- **Webhooks:** signature verification.
- **Laravel:** routes, middleware and a facade, auto-discovered.

Requires PHP 8.1 or later and any [PSR-18](https://www.php-fig.org/psr/psr-18/)
HTTP client. The Laravel integration supports Laravel 11 and 12, which need
PHP 8.2 or later.

## Installation

```bash
composer require ssojet/ssojet-php guzzlehttp/guzzle
```

Guzzle is only a suggestion: any PSR-18 client and PSR-17 factories work, and
the SDK finds them through `php-http/discovery`. You can also pass them to the
constructors explicitly.

## Sign users in (plain PHP)

```php
use SSOJet\SSOJetClient;
use SSOJet\Oidc\Transaction;
use SSOJet\Exception\SSOJetException;

$ssojet = new SSOJetClient([
    'domain'        => 'acme.auth.ssojet.com',          // your SSOJet domain
    'client_id'     => getenv('SSOJET_CLIENT_ID'),
    'client_secret' => getenv('SSOJET_CLIENT_SECRET'),
    'redirect_uri'  => getenv('SSOJET_REDIRECT_URI'), // e.g. https://app.example.com/auth/callback
]);
```

**login.php:** start the login and remember the transaction server-side.

```php
session_start();
$request = $ssojet->createAuthorizationRequest($_GET['returnTo'] ?? '/');
$_SESSION['ssojet_tx'] = $request->transaction->toArray();
header('Location: ' . $request->url);
```

**callback.php** (served at your `redirect_uri`, `/auth/callback` by convention): complete it.

```php
session_start();
$tx = $_SESSION['ssojet_tx'] ?? null;
unset($_SESSION['ssojet_tx']);                      // single use, whatever happens

try {
    if (!is_array($tx)) {
        throw new RuntimeException('No login in progress');
    }
    $result = $ssojet->handleCallback($_GET, Transaction::fromArray($tx));
} catch (SSOJetException | RuntimeException $e) {
    http_response_code(400);
    exit('Sign-in failed.');
}

session_regenerate_id(true);                        // prevent session fixation
$_SESSION['user']   = $result->claims;              // verified ID token claims: sub, email, ...
$_SESSION['tokens'] = $result->tokens->toArray();
header('Location: ' . $result->returnTo);           // always a same-origin path
```

`handleCallback()` rejects SSOJet errors, an expired transaction (10 minutes),
a mismatched `state`, a mismatched `iss` and a missing code. It then exchanges
the code with the PKCE verifier and verifies the ID token (signature, issuer,
audience, expiry and nonce) before returning anything.

### Other calls

```php
$tokens = $ssojet->refreshTokens($refreshToken);          // keeps the old refresh token if SSOJet does not rotate it
$claims = $ssojet->verifyIdToken($idToken);               // throws IdTokenException on any problem
$info   = $ssojet->getUserInfo($accessToken, $claims['sub']);
$url    = $ssojet->getLogoutUrl($idToken);                // null until SSOJet advertises end_session_endpoint
```

Extra authorization parameters (`connection`, `organization`, `login_hint`,
`prompt`, ...) go in the `authorization_params` option or the second argument
of `createAuthorizationRequest()`. Parameters the SDK sets itself (`state`,
`nonce`, `redirect_uri`, ...) cannot be overridden.

### Caching

Discovery and signing keys are fetched once per process. To share them across
requests, pass any PSR-16 cache:

```php
$ssojet = new SSOJetClient($config, cache: $psr16Cache);
```

### Options

| Option | Default | |
|---|---|---|
| `domain` / `issuer` | required | `issuer` for custom domains |
| `client_id`, `client_secret`, `redirect_uri` | required | |
| `scope` | `openid profile email offline_access` | |
| `authorization_params` | `[]` | |
| `leeway` | `60` | seconds of clock skew allowed |
| `id_token_signing_algs` | `['RS256']` | RS256/384/512, ES256/384 only |
| `discovery_ttl`, `jwks_ttl` | `3600` | seconds |
| `jwks_refetch_cooldown` | `30` | seconds between JWKS refetches on an unknown key |
| `transaction_ttl` | `600` | seconds a login attempt stays valid |
| `post_logout_redirect_uri` | none | |

## Laravel

The service provider is auto-discovered. Add your credentials to `.env`:

```dotenv
SSOJET_DOMAIN=acme.auth.ssojet.com
SSOJET_CLIENT_ID=...
SSOJET_CLIENT_SECRET=...
SSOJET_REDIRECT_URI=https://app.example.com/auth/callback
```

Set `SSOJET_REDIRECT_URI` in production. Without it, the callback route's URL
is used, built from the incoming request.

Optionally publish the config:

```bash
php artisan vendor:publish --tag=ssojet-config
```

This gives you:

| Route | Name | |
|---|---|---|
| `GET /auth/login?returnTo=/path` | `ssojet.login` | redirects to SSOJet; forwards `connection_id`, `connection`, `organization`, `login_hint` and `prompt` (nothing else) |
| `GET /auth/callback` | `ssojet.callback` | completes login; regenerates the session id |
| `POST /auth/logout?returnTo=/path` | `ssojet.logout` | CSRF-protected; clears the session |

Protect routes with the `ssojet.auth` middleware:

```php
Route::middleware('ssojet.auth')->group(function () {
    Route::get('/dashboard', function () {
        $user = SSOJet::user();          // verified claims: sub, email, ...
        $token = SSOJet::accessToken();  // refreshed automatically when expired
        // ...
    });
});
```

Guests are redirected to the login route and brought back afterwards; JSON
requests get a 401. A logout form:

```blade
<form method="POST" action="{{ route('ssojet.logout') }}">
    @csrf
    <button>Sign out</button>
</form>
```

`ManagementClient` and `SSOJetClient` are container singletons, built from
`config/ssojet.php`. They use your default cache store, or the one named in
`SSOJET_CACHE_STORE`.

Laravel is not a dependency of this package: plain PHP users never install it.
A Symfony bundle is not available yet.

## Management API

Create a machine-to-machine application in the SSOJet dashboard, then:

```php
use SSOJet\Management\ManagementClient;

$mgmt = new ManagementClient([
    'client_id'     => getenv('SSOJET_MANAGEMENT_CLIENT_ID'),
    'client_secret' => getenv('SSOJET_MANAGEMENT_CLIENT_SECRET'),
    // 'scope' => 'read',                       // default sys_owner
], cache: $psr16Cache);                         // optional: share the token across requests
```

The access token is fetched on first use and cached. It is renewed 60 seconds
before it expires, and once more if SSOJet rejects it.

```php
// Users
$page = $mgmt->users()->list(['limit' => 100, 'search' => 'ada']);
foreach ($page as $user) { /* ... */ }
$page->nextCursor;                              // null on the last page

foreach ($mgmt->users()->iterate() as $user) {  // every page, fetched lazily
    echo $user['email'], "\n";
}

$user = $mgmt->users()->create(['email' => 'ada@example.com', 'first_name' => 'Ada']);
$mgmt->users()->update($user['id'], ['last_name' => 'Lovelace']);  // other fields are preserved
$mgmt->users()->assignRoles($user['id'], $tenantId, [$roleId]);
$mgmt->users()->delete($user['id']);

// Tenants and members
$tenant = $mgmt->tenants()->create(['name' => 'acme', 'domains' => ['acme.com']]);
$mgmt->members()->add($tenant['id'], [$userId]);
$mgmt->members()->assignRoles($tenant['id'], $userId, [$roleId]);
$mgmt->members()->getRoles($tenant['id'], $userId);

// Invitations
$invite = $mgmt->invitations()->invite($tenantId, ['email' => 'new@acme.com'], ['email' => 'owner@acme.com'], [$roleId]);
$mgmt->invitations()->resend($tenantId, $invite['invitation_id']);
$mgmt->invitations()->revoke($tenantId, $invite['invitation_id']);

// Roles and permissions
$perm = $mgmt->permissions()->create(['name' => 'docs:read']);
$role = $mgmt->roles()->create(['name' => 'reader']);
$mgmt->roles()->assignPermissions($role['id'], [$perm['id']]);

// Directories (SCIM), read-only
foreach ($mgmt->directories()->iterateUsers($tenantId, $directoryId) as $scimUser) { /* ... */ }

// Self-serve admin portal for a tenant's IT admin
$session = $mgmt->adminPortal()->createSession($tenantId, '1hour');   // hour, day or week
$session['admin_sso_portal_url'];

// Webhooks and events
$hook = $mgmt->webhooks()->create('https://app.example.com/webhooks/ssojet', ['user.created']);
$hook['secret'];                                // store it; you need it to verify deliveries
$mgmt->webhooks()->test($hook['id']);
$events = $mgmt->events()->list(['event' => ['user.created'], 'from' => new DateTimeImmutable('-1 day')]);
```

Resources are returned as associative arrays, exactly as the API sends them.

The Management API is for server code only. A management token can act on
every tenant: before acting for a signed-in user, check that they may manage
the tenant.

### Errors and retries

Every exception extends `SSOJet\Exception\SSOJetException`. API failures throw
`ApiException` subclasses carrying `statusCode`, `errorKey`, `errorCode` and
`requestId`:

| Status | Exception |
|---|---|
| 400, 422 | `BadRequestException` |
| 401 | `AuthenticationException` |
| 403 | `AuthorizationException` |
| 404 | `NotFoundException` |
| 409 | `ConflictException` (e.g. removing a tenant's last owner) |
| 429, or SSOJet's 401 rate-limit code | `RateLimitException` (`retryAfter`) |
| 5xx | `ServerException` |
| no response | `NetworkException` |

Rate-limited requests are retried with exponential backoff and full jitter,
honouring `Retry-After`; by default there are 2 retries. 5xx responses and
network errors are retried only for idempotent methods (GET, PUT, DELETE), so a
`POST` is never sent twice. To tune this, pass
`retryPolicy: new SSOJet\Http\RetryPolicy(maxRetries: 4)`.

## Webhooks

```php
use SSOJet\Webhook;
use SSOJet\Exception\WebhookVerificationException;

$payload = file_get_contents('php://input');   // the raw body, unmodified

try {
    $event = Webhook::verify($payload, getallheaders(), getenv('SSOJET_WEBHOOK_SECRET'));
} catch (WebhookVerificationException $e) {
    http_response_code(400);
    exit;
}

match ($event['event']) {
    'user.created' => handleUserCreated($event['data']),
    default => null,
};
```

`verify()` checks the `webhook-signature` (HMAC-SHA256 over
`{webhook-id}.{webhook-timestamp}.{body}`, keyed with the secret exactly as
shown). It also rejects timestamps more than 5 minutes old or in the future. In
Laravel, pass `$request->getContent()` and `$request->headers->all()`.

Use `webhook-id` to deduplicate deliveries.

## Development

```bash
composer install
composer test           # PHPUnit
composer analyse        # PHPStan, level max
composer cs             # PHP-CS-Fixer (PSR-12)
```

The tests make no network calls: HTTP is mocked, and an in-process OpenID
provider signs tokens with keys generated for each run.

## License

MIT. See [LICENSE](LICENSE).
