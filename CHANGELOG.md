# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - Unreleased

### Added

- `SSOJetClient`: OpenID Connect login with discovery, PKCE (S256), state and
  nonce, callback validation (including RFC 9207 `iss`), code exchange, ID token
  verification against the JWKS (with a rate-limited refetch on key rotation),
  refresh, userinfo and logout URL.
- `ManagementClient`: users, tenants, members, invitations, roles, permissions,
  directories, admin portal, webhooks and events, with cached client-credentials
  tokens, cursor pagination (`iterate()` generators), retries with backoff and
  jitter, and typed exceptions.
- `Webhook::verify()` for Standard Webhooks signatures.
- Laravel integration: auto-discovered service provider, publishable config,
  login/callback/logout routes (`returnTo` query parameter; the login route
  forwards `connection_id`, `connection`, `organization`, `login_hint` and
  `prompt` to SSOJet), `ssojet.auth` middleware and the `SSOJet` facade.
