# Donate CZ

WordPress plugin pro sběr jednorázových i měsíčních darů přizpůsobený českému prostředí: CZK, české platební brány, QR platby, variabilní symbol a potvrzení o daru. Do webu se vkládá shortcodem, takže funguje v libovolném page builderu.

> **Stav:** ve vývoji (před vydáním 1.0). Hotové jsou milníky M0–M9: formulář a kampaně, platební brány, bankovní převody a párování plateb, měsíční dary, potvrzení o daru, portál dárce, přehledy, vzhled, vícejazyčné weby a ARES. Zbývá M10 (bezpečnostní dokončení a vydání 1.0).

*English:* A WordPress plugin for one-off and monthly donations tailored to the Czech Republic (CZK, Czech payment gateways, QR payments, variable symbols, tax receipts). Under development; milestones M0–M9 are done.

## Požadavky

- WordPress 6.4 nebo novější
- PHP 8.1 nebo novější

## Instalace

1. Stáhněte `donate-cz-X.Y.Z.zip` ze stránky [GitHub Releases](https://github.com/novlib/Donate-cz/releases).
2. V administraci WordPressu otevřete **Pluginy → Instalace pluginů → Nahrát plugin**.
3. Nahrajte ZIP a plugin aktivujte.

Další aktualizace nabídne administrace WordPressu sama (aktualizace z GitHub Releases).

## Vývoj

- Zadání: [`docs/donate-cz-zadani.md`](docs/donate-cz-zadani.md), pravidla projektu: [`CLAUDE.md`](CLAUDE.md).
- Postup pro přispěvatele, kontroly a vydávání: [`CONTRIBUTING.md`](CONTRIBUTING.md).
- Nastavení GitHubu pro správce: [`docs/GITHUB-SETUP.md`](docs/GITHUB-SETUP.md).
- Nastavení platebních bran: [`docs/GATEWAYS.md`](docs/GATEWAYS.md), import bankovních výpisů: [`docs/BANK-IMPORT-CHECKLIST.md`](docs/BANK-IMPORT-CHECKLIST.md).
- Shortcody, bloky, hooky a REST API: [`docs/HOOKS.md`](docs/HOOKS.md).
- Ruční kontrola v page builderech, s Polylangem/WPML a na síti webů: [`docs/BUILDER-CHECKLIST.md`](docs/BUILDER-CHECKLIST.md).
- Minifikované skripty a styly: po změně v `assets/` spusťte `npm ci` a `npm run build` a výsledné `*.min.*` soubory commitněte (CI to kontroluje).
- Nová administrace (React, `src/admin`): `npm ci` a `npm run build:admin` ji sestaví do `assets/app/`. Složka není v repozitáři; balíček ZIP vydání ji obsahuje vždy a `composer build-zip` bez ní skončí chybou.
- Otevřené otázky: [`docs/OPEN-QUESTIONS.md`](docs/OPEN-QUESTIONS.md).
- Změny: [`CHANGELOG.md`](CHANGELOG.md).

## Bezpečnost

Zranitelnosti hlaste soukromě podle [`SECURITY.md`](SECURITY.md).

## Licence

[GPL-2.0-or-later](LICENSE)
