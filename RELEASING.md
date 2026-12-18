# Releasing

[Packagist](https://packagist.org/packages/ssojet/ssojet-php) reads versions
from this repository's git tags; nothing is uploaded. On every `v*` tag,
`.github/workflows/release.yml` checks the tag against `Version::VERSION`,
runs the tests and PHPStan, and creates the GitHub release.

## One-time setup

1. The repository must be public.
2. Sign in to https://packagist.org (with the SSOJet account, ideally logged
   in with GitHub), Submit, and enter
   `https://github.com/ssojet/ssojet-php`. The package name comes from
   `composer.json`: `ssojet/ssojet-php`.
3. Keep the package updated automatically: either authorize the Packagist
   GitHub app for the `ssojet` organization when Packagist asks (it installs
   the webhook itself), or add a webhook by hand in this repository
   (Settings, Webhooks) with payload URL
   `https://packagist.org/api/github?username=<PACKAGIST_USERNAME>`, content
   type `application/json`, and the secret set to the Packagist API token
   from your Packagist profile.

No GitHub secret or environment is needed; the workflow uses the built-in
`GITHUB_TOKEN` to create the release.

## Releasing a version

1. Set `VERSION` in `src/Version.php` and update `CHANGELOG.md`, in a pull
   request. Merge it to `main`. Do not add a `version` field to
   `composer.json`.
2. Tag the merged commit on `main` and push the tag:

   ```sh
   git checkout main && git pull
   git tag v0.1.0 && git push origin v0.1.0
   ```
