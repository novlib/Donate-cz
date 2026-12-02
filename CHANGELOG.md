# Changelog

Všechny podstatné změny tohoto projektu se zapisují do tohoto souboru.

Formát vychází z [Keep a Changelog](https://keepachangelog.com/cs/1.1.0/)
a projekt používá [sémantické verzování](https://semver.org/lang/cs/).

## [Unreleased]

## [0.1.3] - 2026-12-02

### Added

- Testovací vydání pro ověření aktualizátoru.
- Skripty `bin/check-version.php` (kontrola shody verzí) a `bin/bump-version.php` (změna verze na všech místech najednou).
- Skript `bin/build-zip.php` pro sestavení produkčního ZIPu podle `.distignore`.
- Skript `bin/make-signing-key.php` a `bin/sign-release.php` pro podpis vydání klíčem Ed25519.
- Workflow `ci.yml` (lint, phpcs, phpstan, PHPUnit, kontrola verzí, sestavení ZIPu, instalace a aktivace v čistém WordPressu, Plugin Check) a `security.yml` (gitleaks, composer/npm audit, Psalm taint analýza, CodeQL, Dependency Review).
- Pre-commit kontrola tajemství (`.githooks/pre-commit` s gitleaks).
- Soubory repozitáře: `LICENSE`, `SECURITY.md`, `CONTRIBUTING.md`, `docs/GITHUB-SETUP.md`, `readme.txt`, šablony issues a PR, `dependabot.yml`, `CODEOWNERS`.
- Konstanty `DCZ_VERSION`, `DCZ_FILE`, `DCZ_PATH`, `DCZ_URL` (původní `DONATE_CZ_*` zůstávají jako aliasy).

### Changed

- Minimální verze PHP zvýšena na 8.1, minimální verze WordPressu je 6.4.
- Název pluginu v hlavičce je „Donate CZ“, licence GPL-2.0-or-later.
- `release.yml`: akce připnuté na SHA, oprávnění k zápisu jen v jobu vydání, ZIP se sestavuje skriptem `bin/build-zip.php`, k vydání se přikládá `donate-cz-X.Y.Z.zip`, `.sha256`, volitelně `.sig` a build provenance. Soubor `donate-cz.zip` se přikládá dál kvůli updateru ve verzích 0.1.x.

### Security

- Všechny GitHub Actions jsou připnuté na SHA commitu, výchozí oprávnění workflow jsou jen pro čtení.

## [0.1.2] - 2026-12-02

### Changed

- Příprava vydání 0.1.2.

## [0.1.1] - 2026-12-02

### Added

- Aktualizace pluginu z GitHub Releases.

## [0.1.0] - 2026-12-02

### Added

- Základní struktura WordPress pluginu.
- Workflow pro vydání přes GitHub Releases.

[Unreleased]: https://github.com/novlib/Donate-cz/compare/v0.1.3...HEAD
[0.1.3]: https://github.com/novlib/Donate-cz/compare/v0.1.2...v0.1.3
[0.1.2]: https://github.com/novlib/Donate-cz/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/novlib/Donate-cz/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/novlib/Donate-cz/releases/tag/v0.1.0
