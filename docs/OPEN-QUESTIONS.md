# Otevřené otázky a neověřené body

Seznam věcí, které vyžadují rozhodnutí zadavatele nebo ověření mimo vývojové prostředí. Každá položka má stav: **ROZHODNOUT** (potřeba rozhodnutí zadavatele), **OVĚŘIT** (neověřeno, zkontrolovat) nebo **DODAT** (podklady od zadavatele, kap. 21).

## M0: Repozitář, verzování a CI

### Rozpory mezi zadáním a stávajícím stavem repozitáře

1. **ROZHODNOUT – jazyk zdrojových řetězců.** `CLAUDE.md` říká, že texty administrace jsou česky; zadání (kap. 0 bod 6, kap. 16) říká, že zdrojový jazyk je angličtina a čeština se dodá jako překlad `cs_CZ`. Stávající updater (0.1.x) má zdrojové řetězce česky. Do rozhodnutí se nové řetězce v M0 nepřidávaly. Doporučení: zdrojově anglicky + `languages/donate-cz-cs_CZ.po` (vyžaduje úpravu `CLAUDE.md`).
2. **ROZHODNOUT – číslo verze a tag milníku.** Zadání počítá s počáteční verzí `0.1.0` a tagem předvydání po milníku (`v0.1.0-beta.1`), ale v repozitáři už existují vydání `v0.1.0`–`v0.1.2`. M0 zvyšuje minimální PHP na 8.1, což podle kap. 22.1 patří do `MINOR`. Změny jsou proto v `CHANGELOG.md` pod `[Unreleased]` a verze zůstává `0.1.2`. Návrh: při vydání spustit `php bin/bump-version.php 0.2.0-beta.1`. Tag ani vydání se nevytvářely (pravidla `CLAUDE.md`).
3. **ROZHODNOUT – soubor zadání a `CLAUDE.md`.** Zadání (kap. 0 bod 1) chce zadání uložené jako `docs/ZADANI.md` a nově vytvořený `CLAUDE.md`. Repozitář už má `CLAUDE.md` od vlastníka a zadání v `docs/donate-cz-zadani.md`. Soubor se nepřejmenovával; do `CLAUDE.md` byla doplněna sekce *Specification* s odkazem a konvencemi z kap. 2, 3 a 15.
4. **ROZHODNOUT – licence a název.** Zadání určuje licenci `GPL-2.0-or-later` (README dřív uvádělo „To be determined“) a název „Donate CZ“ (dřív „Donate-cz“). Obojí je v M0 nastaveno podle zadání; prosím potvrdit.
5. **ROZHODNOUT – `DCZ_VERSION`.** Zadání: „konstanta `DCZ_VERSION` se z hlavičky odvozuje“. Implementováno jako literál v `donate-cz.php`, jehož shodu s hlavičkou vynucuje `bin/check-version.php` v CI a který mění `bin/bump-version.php`. Čtení hlavičky přes `get_file_data()` při každém požadavku by znamenalo zbytečné čtení souboru. Potvrdit, že je to přijatelné.
6. **ROZHODNOUT – prefix.** WPCS odmítá třípísmenný prefix `dcz` jako příliš krátký; v `phpcs.xml.dist` je proto prefix `dcz_` (plus `DonateCZ` a dočasně starý `donate_cz`). Funkčně odpovídá zadání (`dcz_`).
7. **OVĚŘIT – `Update URI` a název repozitáře.** Zadání uvádí `https://github.com/{vlastník}/donate-cz`, skutečný repozitář je `novlib/Donate-cz` (velké D). Hlavička i updater používají skutečný název. Při případném přejmenování repozitáře se musí změnit obojí.

### Updater a podepisování (souvisí s M10)

8. **DODAT – podpisový klíč.** Klíč Ed25519 zatím neexistuje. Zadavatel ho vygeneruje (`php bin/make-signing-key.php`) a uloží jako secret `DCZ_SIGNING_SECRET_KEY` v prostředí `release` (postup v `docs/GITHUB-SETUP.md`). Dokud chybí, `release.yml` vydá **nepodepsaný** ZIP s varováním (`TODO(donate-cz)` v `release.yml`). Od M10 má být podpis povinný.
9. **OVĚŘIT – kompatibilita se starým updaterem.** Updater 0.1.x hledá u vydání asset přesně `donate-cz.zip` a neověřuje SHA-256 ani podpis. `release.yml` proto kromě `donate-cz-X.Y.Z.zip`, `.sha256` a `.sig` přikládá i `donate-cz.zip` (stejný obsah). Až budou všechny instalace na updateru z M10, lze tento asset zrušit.
10. **ROZHODNOUT – předvydání a starý updater.** Updater 0.1.x bere jen `releases/latest`, tedy nikdy předvydání. Předvydání (`-beta.N`) se proto na webech s 0.1.x nenabídnou; beta kanál přijde s M10.

### Neověřeno lokálně (vývojové prostředí bez WordPressu, databáze a Dockeru)

11. **OVĚŘIT – instalace a aktivace ZIPu v čistém WordPressu.** Akceptační kritérium M0. Lokálně ověřeno jen sestavení a obsah ZIPu (`bin/build-zip.php`, testy `DistBuilderTest`). Samotnou instalaci a aktivaci provádí job `wordpress` v `ci.yml` (WP-CLI, matice PHP 8.1–8.4 × WP 6.4/latest × MySQL 8.0/MariaDB 10.11). Ověří se při prvním běhu CI na GitHubu.
12. **OVĚŘIT – workflow skutečně běží.** `actionlint` 1.7.12 hlásí všechna workflow jako platná, ale běh na GitHubu neproběhl (nic se nepushovalo). Ověřit zejména:
    - formát výstupu `wp plugin check --format=csv` a vyhodnocení chyb (`grep ',ERROR,'`),
    - CodeQL s jazykem `actions` (pro JS se doplní `javascript-typescript` v M2),
    - `dependency-review-action` vyžaduje zapnutý Dependency graph (`docs/GITHUB-SETUP.md`),
    - kombinace WP 6.4 + PHP 8.3/8.4 (WP 6.4 má pro tyto verze PHP jen „beta podporu“; job selže jen na hlášeních obsahujících `donate-cz`).
13. **OVĚŘIT – pre-commit hook.** `.githooks/pre-commit` (gitleaks) je v repozitáři, ale `git config core.hooksPath .githooks` si musí každý vývojář zapnout sám (`CONTRIBUTING.md`); lokálně se konfigurace repozitáře neměnila. Hook bez nainstalovaného gitleaks commit odmítne.
14. **DODAT – kontaktní e-mail pro hlášení zranitelností** do `SECURITY.md` (zatím jen GitHub Private Vulnerability Reporting, `TODO(donate-cz)` v souboru).
15. **ROZHODNOUT – `e2e.yml`.** Zadání (kap. 22.2) uvádí workflow `e2e.yml` (Playwright proti `wp-env`). V M0 není co testovat end-to-end; workflow se založí v M2 spolu s formulářem.
