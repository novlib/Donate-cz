# Contributing to Donate CZ

The full specification is in [`docs/donate-cz-zadani.md`](docs/donate-cz-zadani.md) (Czech). Project rules are in [`CLAUDE.md`](CLAUDE.md).

## Requirements

- PHP 8.1+ with the `sodium`, `zip`, `mbstring`, `openssl` and `json` extensions
- Composer 2
- Node.js 20+ (front-end tooling, from milestone M2)
- [gitleaks](https://github.com/gitleaks/gitleaks) 8.x on your `PATH` (secret scanning before every commit)

## Setup

```sh
composer install
git config core.hooksPath .githooks   # enable the gitleaks pre-commit hook
```

The pre-commit hook (`.githooks/pre-commit`) scans the staged changes with gitleaks and aborts the commit when it finds anything that looks like a secret. It refuses to run without gitleaks. Never bypass it with `--no-verify`. If it reports a false positive, adjust the content; if that is impossible, discuss an allow-list entry in the PR.

**Never commit** API keys, passwords, tokens, private keys or PEM files, `wp-config.php`, `.env`, exports with personal data, or real donor data in fixtures.

## Checks

```sh
composer check          # check-version + phpcs + phpstan + phpunit
composer phpcs          # WordPress-Extra coding standard
composer phpstan        # PHPStan level 6
composer test           # PHPUnit unit tests
composer psalm-taint    # Psalm taint analysis (also runs in security.yml)
composer build-zip      # build/donate-cz-<version>.zip, verified for dev files (needs build:admin first)
npm ci                  # Node 22.22+ or 24: esbuild, @wordpress/scripts, Vitest, jsQR
npm run build           # assets/**/*.min.{js,css}: commit them after changing assets/
npm run build:check     # fails if a committed .min file is stale (CI)
npm run build:admin     # admin app src/admin -> assets/app/ (not committed; CI and release build it)
npm run lint:js         # WordPress JavaScript standards for the admin app
npm run test:js         # Vitest unit and component tests (tests/js)
```

New admin strings in `src/admin` use `@wordpress/i18n` with the `donate-cz` domain; `php bin/i18n.php missing` lists them with the PHP strings and `php bin/i18n.php compile` writes `languages/donate-cz-cs_CZ-dcz-admin-app.json` next to the `.mo` file.

## Branches and commits

- `main` must always be releasable. Work in `feat/…`, `fix/…` or `sec/…` branches and open a PR.
- Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/): `feat:`, `fix:`, `sec:`, `docs:`, `refactor:`, `test:`, `chore:`; `!` or `BREAKING CHANGE:` for incompatible changes.
- Add every user-visible change to `CHANGELOG.md` under `[Unreleased]` (Czech, Keep a Changelog sections, including **Security**).

## Versioning and releases

The `Version:` header in `donate-cz.php` is the single source of truth. Never edit versions by hand:

```sh
php bin/bump-version.php 0.2.0          # or 0.2.0-beta.1
php bin/check-version.php               # all versions must match (CI runs this)
```

`bump-version.php` updates the plugin header, `DCZ_VERSION`, `readme.txt` (`Stable tag`), `composer.json`, `package.json`, `package-lock.json`, and moves the `[Unreleased]` entries of `CHANGELOG.md` under the new version.

A release is published by pushing an annotated tag `vX.Y.Z` (or `vX.Y.Z-beta.N`). `release.yml` then checks the tag against the version and the changelog, runs the tests, builds `donate-cz-X.Y.Z.zip` from `.distignore`, writes the SHA-256, signs it with Ed25519 in the protected `release` environment, attaches build provenance and creates the GitHub Release. Only the project owner creates tags and releases.
