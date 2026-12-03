# Otevřené otázky a neověřené body

Seznam věcí, které vyžadují rozhodnutí zadavatele nebo ověření mimo vývojové prostředí. Každá položka má stav: **ROZHODNOUT** (potřeba rozhodnutí zadavatele), **OVĚŘIT** (neověřeno, zkontrolovat) nebo **DODAT** (podklady od zadavatele, kap. 21).

## M0: Repozitář, verzování a CI

### Rozpory mezi zadáním a stávajícím stavem repozitáře

1. ~~**ROZHODNOUT – jazyk zdrojových řetězců.**~~ **ROZHODNUTO 2. 12. 2026:** zdrojové řetězce anglicky, kompletní překlad `cs_CZ` v `languages/` (podle zadání). `CLAUDE.md` je upravený, úplnost překladu hlídá test a CI.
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

## M1: Jádro a infrastruktura

### Rozhodnutí (schválena zadavatelem 2. 12. 2026)

16. ~~**ROZHODNOUT – sloupec `interval`.**~~ **ROZHODNUTO 2. 12. 2026:** Ponechán název `billing_interval`. Zadání (kap. 3.2) chce v `dcz_subscriptions` sloupec `interval`, což je v MySQL rezervované slovo (každý dotaz by ho musel obalovat zpětnými uvozovkami). Sloupec se jmenuje `billing_interval`, význam i hodnota (`month`) jsou stejné.
17. ~~**ROZHODNOUT – variabilní symbol u trvalých příkazů.**~~ **ROZHODNUTO 2. 12. 2026:** Stálý VS je na úrovni předplatného. Zadání chce `variable_symbol` v `dcz_donations` unikátní, ale měsíční dar převodem má mít stálý VS předplatného (kap. 7.10), takže by se VS opakoval. Řešení: `dcz_subscriptions` má vlastní unikátní `variable_symbol`, obnovovací dary spárované z trvalého příkazu mají v `dcz_donations.variable_symbol` hodnotu `NULL` a vazbu přes `subscription_id`. Generátor VS (M6) bude kontrolovat obě tabulky.
18. ~~**ROZHODNOUT – pozdní potvrzení platby.**~~ **ROZHODNUTO 2. 12. 2026:** Přechody `failed → paid` a `abandoned → paid` zůstávají povolené. Stavový automat povoluje `failed → paid` a `abandoned → paid`: když brána platbu potvrdí (nebo dorazí převod) po vypršení lhůty, peníze se nesmí ztratit. `cancelled` a `refunded` jsou konečné. Prosím potvrdit.
19. ~~**ROZHODNOUT – sloupce navíc oproti kap. 3.2.**~~ **ROZHODNUTO 2. 12. 2026:** Sloupce navíc a tabulka `dcz_audit_log` zůstávají. Přidáno kvůli dalším milníkům: `public_id` v `dcz_donors` a `dcz_receipts` (veřejné odkazy bez interních ID, kap. 23.4), `source_page_id` v `dcz_donations` (reporty podle stránky, kap. 11), `updated_at`, `gateway_method`, `end_at` a `mode` v `dcz_subscriptions`, `currency` a `replaces_id` (opravné potvrzení) v `dcz_receipts`. Nová tabulka `dcz_audit_log` (kap. 23.10).
20. ~~**ROZHODNOUT – IP adresa za proxy/Cloudflare.**~~ **ROZHODNUTO 2. 12. 2026:** V M2 přibude do nastavení volba „Důvěryhodná hlavička s IP“ s výchozí hodnotou „vypnuto“. Ve výchozím stavu se věří jen `REMOTE_ADDR` (hlavičky `X-Forwarded-For` apod. lze podvrhnout). Weby za Cloudflare nebo reverzní proxy musí hlavičku zvolit filtrem `dcz_client_ip` (`docs/HOOKS.md`), jinak všichni dárci sdílí IP proxy a rate limit z M2 by je blokoval společně. Návrh: v M2 přidat do nastavení volbu „Důvěryhodná hlavička s IP“ (vypnuto / `CF-Connecting-IP` / `X-Forwarded-For`).
21. ~~**ROZHODNOUT – zobrazované jméno role.**~~ **ROZHODNUTO 2. 12. 2026:** Překlad názvu role se doplní v M9. Role `dcz_manager` je v databázi uložená s anglickým názvem „Donation manager“ (WordPress ukládá názvy rolí nepřeložené). V administraci uživatelů se zobrazí anglicky, dokud se v M9 nedoplní filtr na překlad názvu role.

### Neověřeno lokálně

22. **OVĚŘIT – aktivace v reálném WordPressu.** Vývojové prostředí nemá WordPress ani databázi. Unit testy pokrývají logiku bez WordPressu (shimy v `tests/support/`). Vytvoření tabulek, rolí a verze schématu, zachování dat po odinstalaci a absenci PHP notices ověřuje job `wordpress` v `ci.yml` (nové kroky „Check tables, schema version and roles after activation“ a „Uninstall keeps data by default“). Ověří se při prvním běhu CI.
23. **OVĚŘIT – integrační testy.** Kap. 15 požaduje integrační testy proti WP test suite / `wp-env`. V M1 je jen smoke test v CI (aktivace, tabulky, role). Plnohodnotná sada `tests/integration` (REST, webhooky, migrace) se založí v M2 spolu s REST endpointy.
24. **OVĚŘIT – soubor `.mo`.** Překlad se kompiluje vlastním nástrojem `bin/i18n.php` (bez gettextu). Formát ověřují unit testy; CI navíc kontroluje `.po` přes `msgfmt --check`. V reálném WordPressu s češtinou zatím neověřeno.

### Bezpečnost a provoz

25. **DODAT/DOPORUČENÍ – `DCZ_ENCRYPTION_KEY`.** Šifrovací klíč tajných údajů se odvozuje z `AUTH_SALT` + `SECURE_AUTH_SALT` a volitelné konstanty `DCZ_ENCRYPTION_KEY` ve `wp-config.php` (doporučeno, alespoň 32 náhodných znaků). Při změně solí WordPressu nebo konstanty nelze uložené klíče bran dešifrovat; „Stav systému“ na to upozorní a je třeba je zadat znovu. Pro rotaci slouží `DCZ_ENCRYPTION_KEY_PREVIOUS`. Postup patří do `docs/UPGRADE.md` / `SECURITY.md` (M10).
26. **Poznámka – síťová aktivace.** Při síťové aktivaci v multisite se tabulky vytvoří hned na prvních 100 webech; ostatní weby se zmigrují při první návštěvě (migrace se spouští na `plugins_loaded`).
27. **Poznámka – bezpečný režim a fronta webhooků.** Bezpečný režim je hotový (příznak, upozornění, opakování migrace s nonce a oprávněním, žádné opakování při každém požadavku). Ukládání webhooků do fronty během bezpečného režimu vznikne s webhook endpointem v M3; upozornění správci e-mailem v M10.

### Výjimky z phpcs (zdokumentované v `phpcs.xml.dist`)

28. Názvy souborů PSR-4 v `includes/` (místo `class-*.php`), přímé dotazy do vlastních tabulek (`DirectDatabaseQuery`; hodnoty vždy přes `prepare()`), typy PHPStan v dokumentačních komentářích, falešná hlášení PHPCompatibility u enumů PHP 8.1, nepřeložené zprávy výjimek (jdou jen do maskovaného logu) a spojování řetězců v testovacích fixturách (aby kontrola tajemství zůstala bez výjimek).

## M2: Kampaně a darovací formulář

### Hotovo z dřívějších bodů

29. **Poznámka k bodu 20.** Volba „Důvěryhodná hlavička s IP“ je v nastavení (sekce „Ochrana proti zneužití“, hodnoty vypnuto / Cloudflare `CF-Connecting-IP` / reverzní proxy `X-Forwarded-For`, výchozí vypnuto). U `X-Forwarded-For` se bere poslední (nejpravější) adresa, tedy ta, kterou doplnila proxy. Filtr `dcz_client_ip` zůstává pro zvláštní případy.

### Odloženo do dalších milníků

30. **Měsíční dary (M4).** Kampaň už umí nastavit četnost „jednorázově / měsíčně / obojí“, ale dokud nejsou předplatná (M4), formulář nabízí jen jednorázový dar. Server měsíční dar odmítne s hláškou „Měsíční dary zatím nejsou k dispozici“.
31. **Skutečné platební brány (M3, M5–M7).** V M2 je k dispozici jen testovací brána `MockGateway` (jen v ladicím režimu nebo s konstantou `DCZ_ENABLE_MOCK_GATEWAY`, nikdy v ostrém režimu). Bez ní formulář zobrazí „Online dary teď nejsou k dispozici“. Refundace, předplatná a e-maily po zaplacení jsou v kódu označené `TODO(donate-cz)` pro M3.
32. **Opuštěné dary (M5).** Dar, který dárce nedokončí, zůstává ve stavu `pending`. Převod na `abandoned` po vypršení lhůty doplní denní cron v M5.
33. **Shortcode `[donate_thankyou]` a stránka poděkování (M8).** Návrat z brány zatím přesměruje na stránku poděkování (kampaň → nastavení → stránka s formulářem → úvodní stránka) s parametrem `dcz_donation`. Obsah poděkování a souhrn daru doplní M8.
34. **Atribut `theme` a šablony v motivu (M8).** Přepsání šablon formuláře z motivu (`templates/`) a atribut `theme` se doplní v M8 spolu s vzhledem. Vzhled se zatím upravuje CSS proměnnými `--dcz-*`.
35. **Minifikace JS a CSS (M9).** Soubory v `assets/` nejsou minifikované a nemají build krok (`npm run build` jen vypíše informaci). Velikost zatím přibližně 20 KB JS a 10 KB CSS bez komprese.
36. **CAPTCHA a nouzové vypnutí (M10).** Turnstile ani hCaptcha zatím nejsou napojené. Adaptivní CAPTCHA (zapne se až při zvýšeném počtu pokusů) a nouzový vypínač darů přijdou v M10. Do té doby chrání formulář honeypot, minimální doba vyplnění a limity pokusů.

### Neověřeno lokálně

37. **OVĚŘIT – formulář v prohlížeči.** Vývojové prostředí nemá WordPress ani prohlížeč. Markup, escapování, přístupnost (popisky, `aria-*`, chybové hlášky) a jedinečnost ID ověřují unit testy, JavaScript prošel jen kontrolou syntaxe (`node --check`). Je potřeba ručně ověřit: šířku 320 px, ovládání jen z klávesnice, čtečku obrazovky (NVDA), chyby v konzoli, modální okno, popupy Elementoru, Divi a Bricks a chování za cache (WP Rocket, LiteSpeed, Cloudflare). Automatizace patří do `e2e.yml` (bod 15), který v M2 ještě nevznikl.
38. **OVĚŘIT – integrační testy (navazuje na bod 23).** REST endpointy, uložení kampaně a migrace na verzi 2 (`dcz_rate_limits`) jsou pokryté unit testy s náhradami WordPressu, ne testy proti skutečnému WordPressu a databázi. Sada `tests/integration` zatím nevznikla.
39. **OVĚŘIT – atomičnost rate limitu.** Počítadlo používá `INSERT … ON DUPLICATE KEY UPDATE` (MySQL/MariaDB). Na skutečné databázi pod souběžnou zátěží zatím neověřeno.

### Odchylky od zadání

40. **Název `methods_override`.** Zadání u kampaně uvádí `payment_gateways_override`. Protože dárce vybírá způsob platby (ne bránu, kap. 5), se pole jmenuje `methods_override` a obsahuje ID způsobů platby (`card`, `bank_button`, `qr`, …). Prosím potvrdit.
41. **Platnost tokenu formuláře.** Token relace platí 2 hodiny (tolerance hodin 60 s). Po vypršení formulář token potichu obnoví a odeslání zopakuje, dárce nic nevyplňuje znovu.
42. **Výchozí limity pokusů.** 10 pokusů z jedné IP a 3 na jeden e-mail za 10 minut, 60 na celý web za hodinu, minimální doba vyplnění 3 s. Hodnoty lze změnit v nastavení. Prosím potvrdit, že vyhovují i při kampaních s náhlým přívalem dárců (např. sbírka po katastrofě); limit celého webu lze zvýšit.

## M3: Stripe a zpracování plateb

### Ověřeno v dokumentaci Stripe (3. 12. 2026)

43. **OVĚŘIT – klíč pro podpis webhooku.** Podpis `Stripe-Signature` se ověřuje jako HMAC-SHA256 nad `časové_razítko.surové_tělo`, tolerance 300 s, a přijme se kterýkoli záznam `v1`. Ověřené jsou také parametry Checkout Session (`mode`, `line_items.price_data`, `client_reference_id`, `metadata`, `payment_intent_data.metadata`, `locale`, `expires_at`), objekty Session a Charge, Refunds API, autentizace HTTP Basic, hlavička `Idempotency-Key` a minimální platba 15,00 Kč. Dokumentace ale výslovně neříká, jestli je klíčem HMAC celý řetězec včetně předpony `whsec_`. Oficiální knihovny ho předávají celý a plugin to dělá stejně. Ověřit první skutečnou notifikací v testovacím režimu (na webu bez chyb „Refused an invalid notification“ v logu).
44. **OVĚŘIT – oprávnění omezeného klíče.** Nápověda doporučuje omezený klíč (`rk_live_…`) s právem zápisu pro Checkout Sessions a Refunds. Plugin také čte Payment Intents (u refundace a u události `charge.refunded`). Přesné názvy oprávnění v administraci Stripe jsem v dokumentaci nedohledal. Ověřit při nastavení, případně upravit text nápovědy.
45. **OVĚŘIT – verze API.** Plugin neposílá hlavičku `Stripe-Version`, takže platí výchozí verze účtu. Používá jen stabilní pole (`payment_status`, `amount_total`, `amount_refunded`, `metadata`). Rozhodnout, zda verzi pevně nastavit. Doporučuji ano, a to na verzi platnou v době prvního ostrého nasazení.

### Odloženo do dalších milníků

46. **Fronta a opakování e-mailů (M10).** E-maily se posílají hned po zaplacení přes `wp_mail()`. Při chybě se zapíše do logu, ale znovu se neposílají. Opakování přes frontu přijde s bezpečným režimem a frontou webhooků v M10. Doporučuji SMTP plugin.
47. **Vzhled e-mailů (M8).** Šablona má jednoduché neutrální rozvržení. Logo a barvy organizace se doplní spolu se vzhledem v M8.
48. **Fronta webhooků v bezpečném režimu (M10).** Když selže migrace databáze, endpoint webhooku se nezaregistruje (odpověď 404) a Stripe notifikaci až 3 dny opakuje. Ukládání do fronty doplní M10.
49. **Souhrny dárců.** Sloupce dárce „celkem darováno“ a „počet darů“ se zatím nepřepočítávají. Seznam darů a plnění kampaní počítají přímo z darů (vrácené částky se odečítají). Přepočet souhrnů doplní M9 (export a statistiky).
50. **Platba přímo na stránce (Payment Element).** M3 používá hostovanou stránku Stripe Checkout (SAQ A, data karty se webu nedotknou). Platba přímo ve formuláři a Apple Pay / Google Pay bez přesměrování mohou přijít později, pokud o ně bude zájem.
51. **Měsíční dary přes Stripe (M4).** Adaptér zatím umí jen jednorázové platby. `create_subscription` vrací chybu a `cancel_subscription` vrací `false`.

### Neověřeno lokálně

52. **OVĚŘIT – end-to-end proti testovacímu prostředí Stripe.** Vývojové prostředí nemá síť do Stripe ani WordPress. Celý tok (vytvoření Checkout Session, notifikace `checkout.session.completed`, duplicitní notifikace, podvržená částka, refundace a událost `charge.refunded`) je pokrytý unit testy s nahraným HTTP klientem a podepsanými notifikacemi. Ručně ověřit v testovacím režimu: karta `4242 4242 4242 4242`, zamítnutá karta, 3-D Secure, refundace z administrace i ze Stripe, opakované doručení události (Stripe CLI `stripe events resend`).
53. **OVĚŘIT – doručování e-mailů.** HTML e-mail s textovou alternativou je otestovaný jen na úrovni generovaného obsahu. Ověřit zobrazení v Gmailu, Seznamu a Outlooku a hodnocení SPF/DKIM s adresou odesílatele na doméně webu.
54. **OVĚŘIT – zámek daru.** Souběžné notifikace ke stejnému daru se serializují přes MySQL `GET_LOCK` (čekání 5 s). Pokud se zámek nepodaří získat, webhook odpoví 500 a Stripe notifikaci zopakuje. Pod skutečnou souběžnou zátěží zatím neověřeno.

### Odchylky od zadání

55. **Refundace se zapisuje dvakrát.** Refundace z administrace se hned zapíše jako událost `refund:{id}`. Následná notifikace `charge.refunded` od Stripe nese stejnou kumulativní částku, a proto se ignoruje. Vrácení v administraci Stripe (mimo plugin) se zpracuje z notifikace. Částka vrácení nikdy nepřesáhne zaplacenou částku. Dárce dostane e-mail o vrácení při každé částečné refundaci.
