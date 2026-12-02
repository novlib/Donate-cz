# CLAUDE.md — Donate-cz

Project instructions for Claude Code and other contributors working in this repository.

## Project overview

- **Project name:** Donate-cz
- **Type:** WordPress plugin for Czech websites.
- **Repository:** `git@github.com:novlib/Donate-cz.git`
- **Distribution:** The plugin will be distributed and updated through GitHub Releases.

## Specification

- The single source of truth for features is [`docs/donate-cz-zadani.md`](docs/donate-cz-zadani.md) (Czech). Read the relevant chapters before working on a milestone (chapter 19 lists milestones M0–M10).
- Where the spec says **OVĚŘIT**, never guess: check the official documentation (spec chapter 20). If it is missing or contradictory, add a `TODO(donate-cz)` in code and an entry in `docs/OPEN-QUESTIONS.md`.
- Security (spec chapter 23) is part of every milestone: every threat in table 23.1 touched by a change needs an automated test.
- Key conventions from the spec (chapters 2, 3 and 15):
  - Slug and text domain `donate-cz`; PHP namespace `DonateCZ\`; prefix `dcz_` / `DCZ_` / `dcz-` for functions, hooks, options, tables, constants and CSS classes.
  - Plugin classes live in `includes/` with PSR-4 file names (`DonateCZ\Core\Plugin` → `includes/Core/Plugin.php`), loaded by `includes/Core/Autoloader.php`; every directory has an `index.php` guard.
  - Unit tests run without WordPress: `tests/support/wp-shims.php` provides the few WordPress functions they need. Inject dependencies (`OptionStore`, `TableWriter`, clocks) instead of calling WordPress directly in logic that needs tests.
  - PHP 8.1+, WordPress 6.4+, `declare(strict_types=1)` in new code, typed properties and return types.
  - Money is stored as integer **haléře** (`BIGINT UNSIGNED`), currency column `CHAR(3)` defaulting to `CZK`; dates in UTC.
  - Custom tables via `dbDelta()` with versioned migrations (`dcz_db_version`); all queries through `$wpdb->prepare()`.
  - Payment state changes only through verified server-to-server notifications or active status queries, never the donor's return URL.
  - No heavy SDKs; thin gateway clients over `wp_remote_request()`; no CDNs, external fonts or trackers.
- Quality gates (run before every milestone commit): `composer check` (check-version, phpcs WordPress-Extra, phpstan level 6, PHPUnit) and `composer psalm-taint`.
- Version changes only through `php bin/bump-version.php <version>`; the `Version:` header in `donate-cz.php` is the single source of truth.

## Language rules

- User-facing strings (admin and frontend) are written in **English** in the source code and translated to **Czech** in `languages/donate-cz-cs_CZ.po` (spec chapters 0.6 and 16; decided by the project owner on 2026-12-02). Every new string needs its Czech translation in the same change: `php bin/i18n.php missing` lists gaps, `php bin/i18n.php compile` rebuilds the `.mo` (both checked by tests and CI).
- Code identifiers, code comments, commit messages and technical documentation must be in **English**. User documentation for the site owner (`CHANGELOG.md`, `docs/OPEN-QUESTIONS.md`, `docs/GATEWAYS.md`) is in Czech, as the spec requires.
- All user-facing strings must be translatable using WordPress i18n functions (`__()`, `_e()`, `esc_html__()`, `esc_attr__()`, `_x()`, `_n()`, etc.) with the plugin's text domain.

## Coding standards

- Follow the [WordPress Coding Standards](https://developer.wordpress.org/coding-standards/) for PHP, JavaScript, CSS and HTML.
- Prefer WordPress core APIs over custom implementations (Settings API, Options API, HTTP API, REST API, Transients, WP_Query, `wp_enqueue_script` / `wp_enqueue_style`, etc.).
- Keep the plugin compatible with current WordPress development best practices and supported PHP versions.
- Prefix all global functions, classes, constants, options, hooks and database keys with a unique plugin prefix to avoid collisions.
- Do not load assets globally; enqueue scripts and styles only where needed.

## Security requirements

All PHP code must follow security best practices:

- **Sanitize** all input (`sanitize_text_field()`, `sanitize_email()`, `absint()`, `esc_url_raw()`, `wp_kses()`, etc.).
- **Escape** all output late (`esc_html()`, `esc_attr()`, `esc_url()`, `wp_kses_post()`, etc.).
- **Verify nonces** for all form submissions, AJAX and state-changing requests (`wp_nonce_field()`, `check_admin_referer()`, `check_ajax_referer()`, `wp_verify_nonce()`).
- **Check capabilities** before privileged actions (`current_user_can()`).
- Use `$wpdb->prepare()` for any direct database queries.
- Prevent direct file access with `defined( 'ABSPATH' ) || exit;` in PHP files.
- REST API endpoints must define a proper `permission_callback`.

## Secrets and credentials

- **Never hardcode or commit** secrets, API keys, passwords, tokens or private credentials.
- Credentials must be configurable at runtime (e.g. plugin settings or `wp-config.php` constants) and never stored in the repository.
- Local environment files (`.env`, etc.) are git-ignored and must stay that way.

## Versioning

- Follow **Semantic Versioning**: `MAJOR.MINOR.PATCH` (e.g. `1.0.0`).
  - MAJOR: incompatible changes.
  - MINOR: backwards-compatible new functionality.
  - PATCH: backwards-compatible bug fixes.
- Keep version information **synchronized** across:
  - the `Version:` field in the main plugin file header,
  - any plugin version constant defined in code,
  - `readme.txt` `Stable tag` (if present),
  - the Git tag / GitHub Release name (e.g. `v1.0.0`).

## Release process

- Releases are published via **GitHub Releases**; the repository should be prepared for a future **GitHub Actions** release workflow (e.g. triggered by a version tag).
- Release ZIP files must contain **only production files** required by WordPress.
- Release ZIPs must **not** include development files, such as:
  - `.git/`, `.github/`, `.gitignore`, `.gitattributes`
  - `CLAUDE.md`, `.claude/`
  - development configuration (`composer.json`/`composer.lock` dev tooling, `package.json`, `phpcs.xml`, `phpunit.xml`, `.editorconfig`, etc.)
  - tests, `node_modules/`, build caches and local environment files
- The ZIP should unpack into a single `donate-cz/` directory.

## Git and release restrictions

- **Do not** run `git commit`, `git push`, create tags, or create GitHub Releases unless explicitly requested by the project owner.

## Working process

- Before making significant architectural changes, explain the proposed approach first and wait for confirmation.
- Keep changes focused and minimal; avoid unrelated refactoring.
