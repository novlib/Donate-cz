# Bezpečnostní politika / Security policy

## Podporované verze

Bezpečnostní opravy dostává aktuální řada `MINOR` a řada předchozí.

| Verze | Podpora |
|---|---|
| aktuální `MINOR` (např. 1.1.x) | ano |
| předchozí `MINOR` (např. 1.0.x) | ano, jen bezpečnostní opravy |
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

Vydání se podepisují klíčem Ed25519 (`bin/make-signing-key.php`, `bin/sign-release.php`). Soukromý klíč je uložen pouze jako secret `DCZ_SIGNING_SECRET_KEY` v GitHub Environment `release` a offline u zadavatele. Veřejné klíče jsou v pluginu v seznamu `ReleaseVerifier::PUBLIC_KEYS`; updater přijme podpis kterýmkoli z nich.

**Důležité:** nainstalované weby věří jen klíčům, které už mají. Vydání podepsané jen novým klíčem by odmítly. Výměna klíče proto vždy vede přes jedno přechodové vydání.

### Plánovaná výměna klíče (bez úniku)

1. Vygenerujte novou dvojici klíčů (`php bin/make-signing-key.php`).
2. Přidejte nový veřejný klíč do `PUBLIC_KEYS` vedle starého a vydejte verzi podepsanou **starým** klíčem.
3. Až většina webů tuto verzi nainstaluje (aspoň jedno `MINOR` vydání), uložte nový soukromý klíč do prostředí `release` a další vydání podepisujte novým klíčem.
4. V dalším vydání starý veřejný klíč z `PUBLIC_KEYS` odeberte.

### Únik soukromého klíče

1. Okamžitě smažte secret `DCZ_SIGNING_SECRET_KEY` v GitHubu a zastavte všechna rozpracovaná vydání.
2. Zkontrolujte, zda nebyla vydána neautorizovaná vydání (seznam GitHub Releases, build provenance), a podezřelá vydání smažte.
3. Vygenerujte novou dvojici klíčů a uložte nový soukromý klíč do prostředí `release`.
4. Připravte bezpečnostní vydání, které v `PUBLIC_KEYS` obsahuje **jen nový** veřejný klíč a sekci `### Security` v poznámkách k vydání (v administraci se zobrazí výrazné upozornění).
5. Toto vydání podepište ještě **starým** klíčem (bezpečně z offline zálohy), jinak by ho nainstalované weby odmítly. Pokud starý klíč není k dispozici, podepište ho novým a vyzvěte provozovatele k ruční aktualizaci ze stránky GitHub Releases.
6. Zveřejněte GitHub Security Advisory s popisem, kterých verzí se únik týká, otiskem nového klíče a doporučením ruční aktualizace pro weby, které automatickou aktualizaci neprovedly.

Útočník se starým klíčem může do doby, než weby nainstalují vydání s novým klíčem, podepsat vlastní balíček. Updater ale stahuje jen z repozitáře `novlib/Donate-cz` na GitHubu, takže útočník by zároveň potřeboval přístup k repozitáři. Proto je důležitá ochrana GitHub účtů (dvoufázové ověření, `docs/GITHUB-SETUP.md`).

## Doporučení pro provoz webu

Dvoufázové ověření pro všechny administrátory, WAF/Cloudflare s pravidly proti botům na stránce s formulářem, omezené (restricted) API klíče platebních bran, zapnutý Stripe Radar, pravidelné zálohy databáze včetně tabulek `dcz_*`, aktuální WordPress a PHP, HTTPS všude (HSTS), omezený přístup k `wp-login.php`, pravidelná kontrola nespárovaných plateb a audit logu.

---

**English summary:** Please report vulnerabilities privately via GitHub Private Vulnerability Reporting (Security tab → *Report a vulnerability*), never in public issues. We acknowledge reports within 72 hours and aim to fix critical issues within 14 days, followed by coordinated disclosure. No bug bounty is offered.
