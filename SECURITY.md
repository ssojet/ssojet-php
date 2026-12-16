# Security Policy

## Reporting a vulnerability

Please do not open a public issue for security problems. Report them privately
through GitHub's "Report a vulnerability" button on this repository (Security
tab).

Include the affected version, a description, and steps to reproduce. We aim to
acknowledge reports within 3 business days and to ship a fix for confirmed
issues as fast as their severity requires. We will credit you unless you ask us
not to.

## Supported versions

Security fixes are released for the latest minor version.

| Version | Supported |
| ------- | --------- |
| 0.1.x   | Yes       |

## What the SDK does for you

- **Login:** authorization code flow with PKCE (S256); 256-bit random `state`,
  `nonce` and code verifier from `random_bytes`; `state` compared in constant
  time before any network call; RFC 9207 `iss` checked when present; login
  transactions expire after 10 minutes and are single-use in the Laravel
  integration.
- **ID tokens:** signature verified against the provider's JWKS; only RS256 by
  default and only asymmetric algorithms can ever be enabled, so `none` and
  HS256 key-confusion tokens are rejected; only RSA/EC signing keys are loaded;
  `iss`, `aud`, `azp`, `exp`, `nbf`/`iat` (with leeway) and `nonce` are checked;
  an unknown `kid` triggers at most one JWKS refetch per cooldown window (30 s),
  so forged tokens cannot be used to flood SSOJet.
- **Transport:** discovery, token and API endpoints must be `https` (plain
  `http` is accepted only for `localhost`).
- **Redirects:** `return_to` is confined to same-origin paths; absolute,
  protocol-relative, backslash and control-character tricks fall back to `/`.
- **Laravel:** the session id and CSRF token are regenerated at sign-in
  (session fixation); logout is `POST` only and CSRF-protected.
- **Webhooks:** HMAC-SHA256 compared with `hash_equals`; timestamps outside the
  tolerance are rejected in both directions. The legacy `ssojet-signature`
  header, which has no timestamp, is never accepted.
- **Errors:** exception messages never contain client secrets, tokens,
  authorization codes or request bodies.

## What remains your responsibility

- Keep `client_secret`, management credentials and webhook secrets out of source
  control and client-side code.
- If you pass a PSR-16 cache, it will hold the Management API access token: use a
  cache private to your application.
- A management token can act on every tenant in the environment. Check that the
  signed-in user may manage a tenant before acting on it for them.
- Treat `CallbackException::$error`/`$errorDescription` as untrusted input:
  escape before display or logging.
