# Bezpečnostní politika / Security policy

## Podporované verze

Bezpečnostní opravy dostává aktuální řada `MINOR` a řada předchozí.

| Verze | Podpora |
|---|---|
| aktuální `MINOR` (např. 0.2.x) | ano |
| předchozí `MINOR` (např. 0.1.x) | ano, jen bezpečnostní opravy |
| starší | ne |

## Jak nahlásit zranitelnost

**Zranitelnosti nikdy nehlaste ve veřejném issue, diskuzi ani pull requestu.**

1. Preferovaný způsob: **GitHub Private Vulnerability Reporting**, tedy záložka *Security* → *Report a vulnerability* na <https://github.com/novlib/Donate-cz/security/advisories/new>.
2. Kontaktní e-mail: <!-- TODO(donate-cz): kontaktní e-mail pro hlášení zranitelností dodá zadavatel (kap. 21). -->

Uveďte prosím: dotčenou verzi, popis a dopad, postup reprodukce nebo proof of concept, případně návrh opravy. Nevkládejte skutečné osobní údaje dárců ani tajné klíče.

## Co se stane dál

- **Do 72 hodin** potvrdíme přijetí hlášení.
- Zranitelnost posoudíme a průběžně vás informujeme.
- Cílem je vydat opravu **kritických chyb do 14 dní** od potvrzení.
- Postupujeme podle **koordinovaného zveřejnění**: podrobnosti zveřejníme až po vydání opravy, po dohodě s vámi. Pokud chcete, uvedeme vás v poděkování.
- **Odměny** (bug bounty) nevyplácíme.

## Postup bezpečnostního vydání

1. Oprava v soukromé větvi nebo v GitHub Security Advisory (soukromý fork).
2. Vydání `PATCH` verze pro všechny podporované řady.
3. Záznam v sekci **Security** v `CHANGELOG.md`.
4. Zveřejnění GitHub Security Advisory, u závažných chyb s CVE.
5. Příznak „bezpečnostní aktualizace“ v metadatech vydání, který v administraci zobrazí výrazné upozornění (updater, milník M10).

## Podepisování vydání a únik podpisového klíče

Vydání se podepisují klíčem Ed25519 (`bin/make-signing-key.php`, `bin/sign-release.php`). Soukromý klíč je uložen pouze jako secret `DCZ_SIGNING_SECRET_KEY` v GitHub Environment `release` a offline u zadavatele. Veřejný klíč je součástí pluginu.

Při podezření na únik soukromého klíče:

1. Okamžitě smažte secret `DCZ_SIGNING_SECRET_KEY` v GitHubu a zastavte všechna rozpracovaná vydání.
2. Vygenerujte novou dvojici klíčů (`php bin/make-signing-key.php`) a uložte nový soukromý klíč do prostředí `release`.
3. Vydejte novou verzi, která obsahuje **nový veřejný klíč** a odebírá starý. Tuto verzi podepište novým klíčem a označte ji jako bezpečnostní aktualizaci; v administraci se zobrazí upozornění.
4. Zkontrolujte, zda nebyla vydána neautorizovaná vydání (seznam GitHub Releases, build provenance), a podezřelá vydání smažte.
5. Zveřejněte GitHub Security Advisory s popisem, kterých verzí se únik týká, a doporučením ruční aktualizace ze stránky GitHub Releases.

## Doporučení pro provoz webu

Dvoufázové ověření pro všechny administrátory, WAF/Cloudflare s pravidly proti botům na stránce s formulářem, omezené (restricted) API klíče platebních bran, zapnutý Stripe Radar, pravidelné zálohy databáze včetně tabulek `dcz_*`, aktuální WordPress a PHP, HTTPS všude (HSTS), omezený přístup k `wp-login.php`, pravidelná kontrola nespárovaných plateb a audit logu.

---

**English summary:** Please report vulnerabilities privately via GitHub Private Vulnerability Reporting (Security tab → *Report a vulnerability*), never in public issues. We acknowledge reports within 72 hours and aim to fix critical issues within 14 days, followed by coordinated disclosure. No bug bounty is offered.
