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
14. **DODAT – kontaktní e-mail pro hlášení zranitelností** do `SECURITY.md` (zatím jen GitHub Private Vulnerability Reporting, `TODO(donate-cz)` v souboru). **ROZHODNUTO 5. 12. 2026:** zadavatel doplní adresu sám; bude to samostatná adresa jen pro bezpečnostní hlášení. Do té doby zůstává v `SECURITY.md` `TODO(donate-cz)`.
15. **ROZHODNOUT – `e2e.yml`.** Zadání (kap. 22.2) uvádí workflow `e2e.yml` (Playwright proti `wp-env`). V M0 není co testovat end-to-end; workflow se založí v M2 spolu s formulářem.

## M1: Jádro a infrastruktura

### Rozhodnutí (schválena zadavatelem 2. 12. 2026)

16. ~~**ROZHODNOUT – sloupec `interval`.**~~ **ROZHODNUTO 2. 12. 2026:** Ponechán název `billing_interval`. Zadání (kap. 3.2) chce v `dcz_subscriptions` sloupec `interval`, což je v MySQL rezervované slovo (každý dotaz by ho musel obalovat zpětnými uvozovkami). Sloupec se jmenuje `billing_interval`, význam i hodnota (`month`) jsou stejné.
17. ~~**ROZHODNOUT – variabilní symbol u trvalých příkazů.**~~ **ROZHODNUTO 2. 12. 2026:** Stálý VS je na úrovni předplatného. Zadání chce `variable_symbol` v `dcz_donations` unikátní, ale měsíční dar převodem má mít stálý VS předplatného (kap. 7.10), takže by se VS opakoval. Řešení: `dcz_subscriptions` má vlastní unikátní `variable_symbol`, obnovovací dary spárované z trvalého příkazu mají v `dcz_donations.variable_symbol` hodnotu `NULL` a vazbu přes `subscription_id`. Generátor VS (M6) bude kontrolovat obě tabulky.
18. ~~**ROZHODNOUT – pozdní potvrzení platby.**~~ **ROZHODNUTO 2. 12. 2026:** Přechody `failed → paid` a `abandoned → paid` zůstávají povolené. Stavový automat povoluje `failed → paid` a `abandoned → paid`: když brána platbu potvrdí (nebo dorazí převod) po vypršení lhůty, peníze se nesmí ztratit. `cancelled` a `refunded` jsou konečné. Prosím potvrdit.
19. ~~**ROZHODNOUT – sloupce navíc oproti kap. 3.2.**~~ **ROZHODNUTO 2. 12. 2026:** Sloupce navíc a tabulka `dcz_audit_log` zůstávají. Přidáno kvůli dalším milníkům: `public_id` v `dcz_donors` a `dcz_receipts` (veřejné odkazy bez interních ID, kap. 23.4), `source_page_id` v `dcz_donations` (reporty podle stránky, kap. 11), `updated_at`, `gateway_method`, `end_at` a `mode` v `dcz_subscriptions`, `currency` a `replaces_id` (opravné potvrzení) v `dcz_receipts`. Nová tabulka `dcz_audit_log` (kap. 23.10).
20. ~~**ROZHODNOUT – IP adresa za proxy/Cloudflare.**~~ **ROZHODNUTO 2. 12. 2026:** V M2 přibude do nastavení volba „Důvěryhodná hlavička s IP“ s výchozí hodnotou „vypnuto“. Ve výchozím stavu se věří jen `REMOTE_ADDR` (hlavičky `X-Forwarded-For` apod. lze podvrhnout). Weby za Cloudflare nebo reverzní proxy musí hlavičku zvolit filtrem `dcz_client_ip` (`docs/HOOKS.md`), jinak všichni dárci sdílí IP proxy a rate limit z M2 by je blokoval společně. Návrh: v M2 přidat do nastavení volbu „Důvěryhodná hlavička s IP“ (vypnuto / `CF-Connecting-IP` / `X-Forwarded-For`).
21. ~~**ROZHODNOUT – zobrazované jméno role.**~~ **ROZHODNUTO 2. 12. 2026:** Překlad názvu role se doplní v M9. Role `dcz_manager` je v databázi uložená s anglickým názvem „Donation manager“ (WordPress ukládá názvy rolí nepřeložené). V administraci uživatelů se zobrazí anglicky, dokud se v M9 nedoplní filtr na překlad názvu role. **Hotovo v M9, část 1:** filtr `gettext_with_context_default` překládá název v kontextu „User role“.

### Neověřeno lokálně

22. **OVĚŘIT – aktivace v reálném WordPressu.** Vývojové prostředí nemá WordPress ani databázi. Unit testy pokrývají logiku bez WordPressu (shimy v `tests/support/`). Vytvoření tabulek, rolí a verze schématu, zachování dat po odinstalaci a absenci PHP notices ověřuje job `wordpress` v `ci.yml` (nové kroky „Check tables, schema version and roles after activation“ a „Uninstall keeps data by default“). Ověří se při prvním běhu CI.
23. **OVĚŘIT – integrační testy.** Kap. 15 požaduje integrační testy proti WP test suite / `wp-env`. V M1 je jen smoke test v CI (aktivace, tabulky, role). Plnohodnotná sada `tests/integration` (REST, webhooky, migrace) se založí v M2 spolu s REST endpointy.
24. **OVĚŘIT – soubor `.mo`.** Překlad se kompiluje vlastním nástrojem `bin/i18n.php` (bez gettextu). Formát ověřují unit testy; CI navíc kontroluje `.po` přes `msgfmt --check`. V reálném WordPressu s češtinou zatím neověřeno.

### Bezpečnost a provoz

25. **DODAT/DOPORUČENÍ – `DCZ_ENCRYPTION_KEY`.** Šifrovací klíč tajných údajů se odvozuje z `AUTH_SALT` + `SECURE_AUTH_SALT` a volitelné konstanty `DCZ_ENCRYPTION_KEY` ve `wp-config.php` (doporučeno, alespoň 32 náhodných znaků). Při změně solí WordPressu nebo konstanty nelze uložené klíče bran dešifrovat; „Stav systému“ na to upozorní a je třeba je zadat znovu. Pro rotaci slouží `DCZ_ENCRYPTION_KEY_PREVIOUS`. Postup patří do `docs/UPGRADE.md` / `SECURITY.md` (M10).
26. **Poznámka – síťová aktivace.** Při síťové aktivaci v multisite se tabulky vytvoří hned na prvních 100 webech; ostatní weby se zmigrují při první návštěvě (migrace se spouští na `plugins_loaded`).
27. **Poznámka – bezpečný režim a fronta webhooků.** Bezpečný režim je hotový (příznak, upozornění, opakování migrace s nonce a oprávněním, žádné opakování při každém požadavku). Ukládání webhooků do fronty během bezpečného režimu vznikne s webhook endpointem v M3; upozornění správci e-mailem v M10. **HOTOVO v M10 (část 2):** při přechodu do bezpečného režimu dostane správce e-mail; fronta viz bod 48.

### Výjimky z phpcs (zdokumentované v `phpcs.xml.dist`)

28. Názvy souborů PSR-4 v `includes/` (místo `class-*.php`), přímé dotazy do vlastních tabulek (`DirectDatabaseQuery`; hodnoty vždy přes `prepare()`), typy PHPStan v dokumentačních komentářích, falešná hlášení PHPCompatibility u enumů PHP 8.1, nepřeložené zprávy výjimek (jdou jen do maskovaného logu) a spojování řetězců v testovacích fixturách (aby kontrola tajemství zůstala bez výjimek).

## M2: Kampaně a darovací formulář

### Hotovo z dřívějších bodů

29. **Poznámka k bodu 20.** Volba „Důvěryhodná hlavička s IP“ je v nastavení (sekce „Ochrana proti zneužití“, hodnoty vypnuto / Cloudflare `CF-Connecting-IP` / reverzní proxy `X-Forwarded-For`, výchozí vypnuto). U `X-Forwarded-For` se bere poslední (nejpravější) adresa, tedy ta, kterou doplnila proxy. Filtr `dcz_client_ip` zůstává pro zvláštní případy.

### Odloženo do dalších milníků

30. **Měsíční dary (M4).** Kampaň už umí nastavit četnost „jednorázově / měsíčně / obojí“, ale dokud nejsou předplatná (M4), formulář nabízí jen jednorázový dar. Server měsíční dar odmítne s hláškou „Měsíční dary zatím nejsou k dispozici“.
31. **Skutečné platební brány (M3, M5–M7).** V M2 je k dispozici jen testovací brána `MockGateway` (jen v ladicím režimu nebo s konstantou `DCZ_ENABLE_MOCK_GATEWAY`, nikdy v ostrém režimu). Bez ní formulář zobrazí „Online dary teď nejsou k dispozici“. Refundace, předplatná a e-maily po zaplacení jsou v kódu označené `TODO(donate-cz)` pro M3.
32. ~~**Opuštěné dary (M5).**~~ **Provedeno v M5**, viz bod 80.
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

46. **Fronta a opakování e-mailů (M10).** E-maily se posílají hned po zaplacení přes `wp_mail()`. Při chybě se zapíše do logu, ale znovu se neposílají. Opakování přes frontu přijde s bezpečným režimem a frontou webhooků v M10. Doporučuji SMTP plugin. **HOTOVO v M10 (část 2):** neodeslaný e-mail se uloží a zkusí znovu po 5 minutách, 30 minutách, 2, 6 a 24 hodinách; pak se zahodí (chyba zůstane v logu), takže osobní údaje ve frontě zůstanou nejdéle asi 33 hodin. Nejvýše 50 zpráv, přílohy do 2 MB. Testovací e-maily se neopakují.
47. **Vzhled e-mailů (M8).** Šablona má jednoduché neutrální rozvržení. Logo a barvy organizace se doplní spolu se vzhledem v M8.
48. **Fronta webhooků v bezpečném režimu (M10).** Když selže migrace databáze, endpoint webhooku se nezaregistruje (odpověď 404) a Stripe notifikaci až 3 dny opakuje. Ukládání do fronty doplní M10. **HOTOVO v M10 (část 2):** v bezpečném režimu webhook dál funguje: notifikaci ověří platební brána jako obvykle (podpis nebo dotaz na stav, obojí bez tabulek pluginu) a ověřené události se uloží do fronty (volba `dcz_webhook_queue`, nejvýše 1000 událostí); brána dostane 200. Když je fronta plná nebo zamčená, odpověď je 503 a brána to zkusí znovu. Po skončení bezpečného režimu frontu zpracuje úloha WP-Cron pro čekající platby; neúspěšné události ve frontě zůstávají a zkoušejí se znovu. Ukládají se ověřené události, ne surové požadavky, protože podpis Stripe platí jen 5 minut.
49. **Souhrny dárců.** Sloupce dárce „celkem darováno“ a „počet darů“ se zatím nepřepočítávají. Seznam darů a plnění kampaní počítají přímo z darů (vrácené částky se odečítají). Přepočet souhrnů doplní M9 (export a statistiky). **Hotovo v M9, část 2:** souhrny se přepočítají při každé změně stavu nebo vrácení ostrého daru a při sloučení dárců; existující dárce naplní jednou migrace databáze (verze 10). Seznam dárců řadí podle uložených sloupců, takže už nesčítá všechny dary při každém zobrazení. Počítají se dary v CZK (stejně jako dosud v seznamu), dary v jiné měně ukazuje detail dárce zvlášť. **Změněno ve verzi 1.0.7 (bod 179):** administrace už uložené sloupce nečte, souhrny počítá dotazem nad dary včetně volitelných testovacích darů.
50. **Platba přímo na stránce (Payment Element).** M3 používá hostovanou stránku Stripe Checkout (SAQ A, data karty se webu nedotknou). Platba přímo ve formuláři a Apple Pay / Google Pay bez přesměrování mohou přijít později, pokud o ně bude zájem.
51. **Měsíční dary přes Stripe (M4).** Adaptér zatím umí jen jednorázové platby. `create_subscription` vrací chybu a `cancel_subscription` vrací `false`.

### Neověřeno lokálně

52. **OVĚŘIT – end-to-end proti testovacímu prostředí Stripe.** Vývojové prostředí nemá síť do Stripe ani WordPress. Celý tok (vytvoření Checkout Session, notifikace `checkout.session.completed`, duplicitní notifikace, podvržená částka, refundace a událost `charge.refunded`) je pokrytý unit testy s nahraným HTTP klientem a podepsanými notifikacemi. Ručně ověřit v testovacím režimu: karta `4242 4242 4242 4242`, zamítnutá karta, 3-D Secure, refundace z administrace i ze Stripe, opakované doručení události (Stripe CLI `stripe events resend`).
53. **OVĚŘIT – doručování e-mailů.** HTML e-mail s textovou alternativou je otestovaný jen na úrovni generovaného obsahu. Ověřit zobrazení v Gmailu, Seznamu a Outlooku a hodnocení SPF/DKIM s adresou odesílatele na doméně webu.
54. **OVĚŘIT – zámek daru.** Souběžné notifikace ke stejnému daru se serializují přes MySQL `GET_LOCK` (čekání 5 s). Pokud se zámek nepodaří získat, webhook odpoví 500 a Stripe notifikaci zopakuje. Pod skutečnou souběžnou zátěží zatím neověřeno.

### Odchylky od zadání

55. **Refundace se zapisuje dvakrát.** Refundace z administrace se hned zapíše jako událost `refund:{id}`. Následná notifikace `charge.refunded` od Stripe nese stejnou kumulativní částku, a proto se ignoruje. Vrácení v administraci Stripe (mimo plugin) se zpracuje z notifikace. Částka vrácení nikdy nepřesáhne zaplacenou částku. Dárce dostane e-mail o vrácení při každé částečné refundaci.

## M4: Měsíční dary, PayPal, GoPay a dárcovský portál

### Ověřeno v dokumentaci (3. 12. 2026)

56. **Stripe Billing.** Ověřeno: Checkout v režimu `subscription` s `price_data.recurring.interval=month` (bez předem založených produktů), `subscription_data.metadata`, událost `invoice.paid` jako signál k zaplacení, pole `amount_paid`, `billing_reason` a `parent.subscription_details` (API 2025-03-31.basil a novější; pro starší verze plugin čte i dřívější pole `subscription` a `subscription_details`), zrušení `DELETE /v1/subscriptions/{id}` a dohledání platby faktury přes `GET /v1/invoice_payments`. **OVĚŘIT:** souvisí s bodem 45 (verze API účtu). Událost `customer.subscription.updated` plugin nepoužívá: stav řídí faktury a `customer.subscription.deleted`.
57. **GoPay.** Ověřeno: OAuth2 (`/oauth2/token`, Basic, `scope=payment-all`, platnost 30 min), `POST /payments/payment` (částka v haléřích, `order_number` max. 128 znaků, `target.goid`, `callback`), notifikace HTTP GET jen s `id`, `GET /payments/payment/{id}`, stavy plateb, `recurrence` s `ON_DEMAND`, `create-recurrence`, `void-recurrence` a refundace (form-urlencoded `amount`). U `ON_DEMAND` lze podle dokumentace „měnit částku a další parametry u každé platby“ (využívá změna částky z odkazu pro správu). **OVĚŘIT:** nejzazší povolené `recurrence_date_to`. Dokumentace maximum neuvádí, jen to, že datum musí být v budoucnu a za posledním dnem platby. V ukázce používá `2099-12-31`. Plugin posílá +10 let (`TODO(donate-cz)` v `GoPayGateway`).
58. **PayPal – co ověřit v sandboxu.** Ověřeno: OAuth2, tělo `POST /v2/checkout/orders` včetně `experience_context`, odkaz `payer-action`/`approve`, `PayPal-Request-Id`, produkty, plány s `fixed_price`, předplatné s `custom_id`, zrušení (`/cancel`, odpověď 204), `verify-webhook-signature` (tělo musí zůstat nezměněné) a názvy událostí. **V dokumentaci jsem nenašel, OVĚŘIT první sandbox platbou** (všude `TODO(donate-cz)`):
    - pole odpovědi capture (`purchase_units[].payments.captures[]` s `status` a `amount`);
    - obsah `PAYMENT.SALE.COMPLETED` (`id`, `billing_agreement_id`, `custom`, `amount.total`, `amount.currency`);
    - `custom_id` a `seller_payable_breakdown.total_refunded_amount` v `PAYMENT.CAPTURE.REFUNDED`;
    - zda PayPal u CZK přijímá dvě desetinná místa (CZK není v seznamu měn bez desetin);
    - ostrá adresa API `https://api-m.paypal.com` (v dokumentaci jen v ukázkách);
    - `application_context` u předplatného je označené jako zastaralé, ale dokumentace neuvádí náhradu;
    - zda přepsání ceny (`plan.billing_cycles[].pricing_scheme.fixed_price`) při vytvoření předplatného platí jen pro toto předplatné (viz bod 73).

### Rozhodnout

59. ~~**ROZHODNOUT – GoPay „na vyžádání“ místo automatického opakování.**~~ **ROZHODNUTO 3. 12. 2026:** Platí `ON_DEMAND` podle návrhu. Doplnit: „Stav systému“ upozorní, když WP-Cron zpožďuje strhávání plateb, a `docs/GATEWAYS.md` popíše nastavení systémového cronu. **Provedeno:** „Stav systému“ má řádek „Úloha měsíčních plateb“, který varuje při zpoždění nad 2 hodiny, chybějícím naplánování a při `DISABLE_WP_CRON` bez běžícího systémového cronu. Postup je v `docs/GATEWAYS.md` (oddíl Systémový cron). Původní zdůvodnění: Zadání (kap. 7.4) preferuje automatické opakování, kdy si GoPay strhává sám. Dokumentace ale nepopisuje, jak GoPay oznamuje následné automatické platby (notifikace nese jen `id` a `parent_id`, chybí vazba na konkrétní měsíc a dar). Plugin proto používá `ON_DEMAND`: každou měsíční platbu vytvoří sám jako nový dar (vlastní `order_number`) a stav ověří dotazem. Nevýhody: potřebuje funkční WP-Cron, funguje jen s kartou a GoPay musí opakování v ostrém provozu povolit. Pokud preferujete automatický režim, je potřeba od GoPay zjistit formát notifikací následných plateb.
60. ~~**ROZHODNOUT – pravidla upomínání.**~~ **ROZHODNUTO 3. 12. 2026:** Platí návrh s doplněními: počet pokusů a rozestup mezi nimi se nastavují v administraci; dárce dostane e-mail s odkazem na novou platbu po každé neúspěšné platbě (ne jen po první); po zrušení měsíčního daru dostane e-mail s odkazem na jeho obnovení. **Provedeno:** nastavení „Pokusů o platbu před zrušením“ (1–10, výchozí 3) a „Dní mezi pokusy“ (1–14, výchozí 3) platí pro GoPay a pro počet neúspěchů u nově vytvořených plánů PayPal. Stripe se řídí svými Smart Retries. Správce dostává e-mail jen při první neúspěšné platbě v řadě. Odkaz „na novou platbu“ je „Zaplatit jinou kartou“ na stránce pro správu, odkaz „na obnovení“ je „Obnovit měsíční dar“ tamtéž. Původní návrh: Brány, které strhávají samy (Stripe, PayPal), si opakování řídí podle svého nastavení (Stripe Smart Retries; PayPal plán s `payment_failure_threshold=3`, pak předplatné pozastaví a plugin ho zruší i v PayPalu). U GoPay plugin opakuje platbu po 3 dnech, nejvýše třikrát, a pak měsíční dar zruší a ukončí opakování v GoPay. Dárce i správce dostanou e-mail jen při první neúspěšné platbě v řadě.
61. **Platba po zrušení.** Když brána strhne platbu těsně předtím, než zpracuje zrušení (souběh), plugin ji zapíše jako zaplacený dar, protože peníze skutečně přišly. Měsíční dar ale zůstane zrušený. Případnou refundaci provede správce ručně.
62. ~~**Plán PayPal pro každou částku.**~~ **ROZHODNUTO 3. 12. 2026:** Pokud PayPal API umožňuje přepsat cenu při vytvoření předplatného, plugin ho použije; plán pro každou částku zůstane jen jako záložní řešení. Volnou částku měsíčního daru přes PayPal plugin zaokrouhlí na celé desítky Kč. **Provedeno:** zaokrouhlení (polovina nahoru, v mezích kampaně, pokrytý poplatek se navýší) na serveru, formulář ho předem ukáže. Přepsání ceny je naprogramované, ale **vypnuté**, dokud se v sandboxu neověří (bod 73). Dokumentace ho popisuje, ale neříká, zda se netýká i ostatních předplatných plánu (u `revise` uvádí, že změna ceny platí „pro stávající i budoucí předplatné“). Zapnutí: přepínač v **Nastavení → Měsíční dary** (bod 73). Když PayPal přepsání odmítne, použije se plán pro danou částku. Původní stav: Zadání zmiňuje plán „podle částky a kampaně“. Plugin vytváří jeden plán pro každou částku a měnu (zvlášť pro testovací a ostrý režim i pro každé Client ID) a ukládá je do volby `dcz_paypal_catalog`. Kampaň určuje `custom_id` předplatného, plán ji znát nemusí. Přepsání ceny při vytvoření předplatného (`plan.billing_cycles[].pricing_scheme`) plugin nepoužívá: podle dokumentace mění cenu i budoucích plateb a jeho chování u nového předplatného není jednoznačně popsané.
63. ~~**Odkaz pro správu v e-mailech.**~~ **ROZHODNUTO 3. 12. 2026:** Odkaz dál platí 30 dní, ale smí jen zrušit měsíční dar a změnit jeho částku. Osobní údaje, historie darů a potvrzení se zobrazí až po přihlášení do portálu jednorázovým odkazem. Každý e-mail obsahuje nově vygenerovaný odkaz. **Provedeno:** odkaz neotevírá relaci portálu. Stránka pro jeden měsíční dar ukazuje kampaň, částku, stav a datum další platby a nabízí zrušení, změnu částky, platbu jinou kartou (po splatnosti), obnovení (zrušený dar) a zaslání přihlašovacího odkazu na e-mail dárce. Akce jsou omezené (10 za hodinu na měsíční dar, 30 na IP). Změna částky: Stripe a GoPay na místě od další platby; PayPal vyžaduje souhlas plátce, proto se založí nový měsíční dar s novou částkou. Původní stav: Odkaz `{manage_link}` je podepsaný (HMAC), platí 30 dní a otevře portál přihlášený jako daný dárce. Kdo e-mail přepošle, předá i přístup k portálu (vidí dary a může měsíční dar zrušit). Všechny dříve odeslané odkazy jde zneplatnit změnou `manage_token_hash` předplatného, tlačítko pro to v administraci zatím není. Kratší platnost je možná.
64. **E-maily měsíčních darů.** Za každou měsíční platbu dostane dárce e-mail „Děkujeme za váš měsíční dar“ místo běžného potvrzení o přijetí daru. Správce dostává e-mail jen o novém, neúspěšném a zrušeném měsíčním daru, ne o každé platbě. Každý e-mail lze vypnout kromě přihlašovacího odkazu do portálu.

### Odloženo do dalších milníků

65. **Změna platební karty.** Zadání (kap. 8.4) chce v upomínce odkaz na aktualizaci platební metody. Od rozhodnutí k bodům 60 a 63 vede odkaz z e-mailu o neúspěšné platbě na „Zaplatit jinou kartou“: založí se nový měsíční dar a starý skončí po zaplacení nového. Přímá výměna karty u stávajícího předplatného (Stripe Customer Portal, `POST /v1/billing_portal/sessions`) není napojená a lze ji doplnit později.
66. **Portál: profil, potvrzení, GDPR.** Úprava osobních údajů, stažení potvrzení o daru (M7) a exportéry a mazání osobních údajů pro nástroje GDPR ve WordPressu (kap. 9 a 14.4) v portálu zatím nejsou. Mazání tokenů dárce je připravené (`TokenStore::delete_for_donor`). Volitelné propojení s účtem WordPressu také zatím chybí.
67. **Počet plateb a datum ukončení.** Datový model zná počet plateb (`installments_total`, po dosažení se měsíční dar dokončí a zruší i v bráně) i datum ukončení (`end_at`). Formulář je zatím nenabízí a datum ukončení se zatím nevyhodnocuje.
68. **Refundace plateb měsíčních darů PayPal a události `PAYMENT.SALE.REFUNDED` a `.REVERSED`.** Refundaci plateb předplatného PayPal plugin neprovádí (zobrazí hlášku, ať správce vrací v účtu PayPal), protože API pro refundaci „sale“ je ve v1 a v aktuální dokumentaci jsem ho nedohledal. Plugin také zatím nezpracovává události o refundaci a reverzaci těchto plateb.
69. ~~**Režim připomínky (kap. 8.3) a „čekající platby“ cron (kap. 7.9).**~~ **Provedeno v M5**, viz body 77 a 80.

### Neověřeno lokálně

70. **OVĚŘIT – end-to-end měsíčních darů.** Celý tok (založení, obnovení simulovaným webhookem, neúspěšná platba, zrušení z portálu i z administrace) pokrývají unit testy s nahraným HTTP klientem pro Stripe, PayPal i GoPay. Proti sandboxům se zatím nezkoušelo. Ověřit:
    - Stripe: Test Clock pro posun času a karta `4000 0000 0000 0341`, jejíž platba selže až po založení předplatného;
    - PayPal: sandbox s Subscriptions;
    - GoPay: sandbox s povoleným opakováním;
    - WP-Cron na skutečném webu.
71. **OVĚŘIT – přerušené stržení.** Když proces spadne mezi uložením měsíční platby a odpovědí GoPay, dar zůstane otevřený bez ID platby. Plugin pak další platbu nespustí a jednou denně zapíše chybu do logu. Správce musí stav ověřit v GoPay a dar ručně uzavřít; nástroj pro to v administraci zatím chybí. Doplnit spolu s „čekajícími platbami“.
72. **OVĚŘIT – portál za cache a CDN.** Stránka portálu posílá hlavičky `no-cache` a `Referrer-Policy: no-referrer` a nastavuje `DONOTCACHEPAGE`. Ověřit s WP Rocket, LiteSpeed Cache a Cloudflare (APO), že se stránka s přihlášeným dárcem neuloží do cache a že se cookie `dcz_portal` nastaví.

### Doplnění po rozhodnutí 3. 12. 2026

73. ~~**OVĚŘIT – přepsání ceny PayPal v sandboxu.**~~ **ROZHODNUTO 3. 12. 2026, čeká na ověření v sandboxu:** Přepsání ceny zůstane vypnuté, dokud ho vlastník neověří v sandboxu. Do té doby plugin vytváří plán pro každou částku. **Provedeno:** konstanta nahrazena přepínačem v **Nastavení → Měsíční dary** („PayPal: cena měsíčního daru bez plánu pro každou částku“, výchozí vypnuto, s upozorněním). Postup ověření:
    1. v sandboxu zapnout přepínač a založit dvě předplatná s různou částkou;
    2. ověřit, že první platba (`PAYMENT.SALE.COMPLETED`) každého z nich má svou částku;
    3. ověřit, že se nezměnila cena základního plánu (`GET /v1/billing/plans/{id}`) ani částka prvního předplatného.
    `TODO(donate-cz)` je v `PayPalGateway::create_subscription`.
74. ~~**Stripe – změna částky.**~~ **ROZHODNUTO 3. 12. 2026:** Vzato na vědomí. Ověřeno v dokumentaci: `POST /v1/subscriptions/{id}` s `items[0][id]` a `items[0][price_data]` vyžaduje ID produktu (`price_data.product`, ne `product_data`), proto plugin předplatné nejdřív načte. `proration_behavior=none` znamená, že nová cena platí od další faktury. Fakturu, kterou Stripe připravil před změnou, plugin přijme i se starou částkou (porovnává s poslední zaplacenou platbou), jinou částku odmítne.
75. ~~**Dvojí zaplacení nového měsíčního daru.**~~ **ROZHODNUTO 3. 12. 2026:** Ruční řešení neschváleno. Během rozpracované výměny karty se má znovu použít nedokončený odkaz; pokud přesto vzniknou dva dary, plugin přebytečný sám zruší a pošle správci e-mail. **Provedeno:** nový měsíční dar si pamatuje, ze kterého vznikl (`restart_of`), a adresu platební stránky. Opakované „Zaplatit jinou kartou“ nebo „Obnovit“ se stejnou částkou do hodiny (`DonationService::RESTART_REUSE_TTL`) vrátí tutéž nezaplacenou platební stránku; jiná částka nebo starší stránka založí nový pokus. Když se zaplatí druhý nový dar ze stejného původního, plugin ho zruší s důvodem `duplicate` (dárce nedostane e-mail o zrušení) a správci pošle e-mail „Měsíční dar vyžaduje zásah“, protože první platbu druhého daru může být vhodné vrátit. Testy: `SubscriptionFlowTest::test_repeated_restart_reuses_the_unfinished_payment_page`, `test_second_paid_replacement_is_cancelled_and_reported`.
76. ~~**Nezdařené zrušení nahrazeného daru.**~~ **ROZHODNUTO 3. 12. 2026:** Pouhý zápis do logu neschválen. Zrušení se opakuje (3 pokusy v řádu hodin), při selhání dostane správce e-mail, upozornění v administraci a dar v **Měsíční dary** je označen „Vyžaduje zásah“. GoPay (strhává plugin) se zruší rovnou lokálně. **Provedeno:** fronta `CancellationQueue` (volba `dcz_cancel_queue`) zkouší zrušení znovu v hodinové cron úloze 1, 3 a 6 hodin po prvním neúspěchu. Po posledním neúspěchu pošle správci jednou e-mail (šablonu nelze vypnout, aby se upozornění neztratilo), administrace zobrazí chybové upozornění s počtem darů a seznam štítek „Vyžaduje zásah“. Záznam zmizí, jakmile je dar zrušený (i ručně správcem nebo bránou). Platí i pro zrušení duplicitního daru z bodu 75. GoPay a ostatní dary strhávané pluginem se zruší lokálně i bez potvrzení brány, takže se další platba nestrhne. Testy: `SubscriptionFlowTest::test_refused_cancellation_is_retried_then_needs_attention`, `test_refused_cancellation_succeeds_on_a_retry`, `test_plugin_charged_donation_is_cancelled_locally_when_the_gateway_refuses`, `SubscriptionsAdminTest`, `SubscriptionEmailsTest`.

## M5: Platební brány s českým zaměřením

### Rozhodnutí vlastníka 3. 12. 2026

77. ~~**Měsíční dary u bran bez opakovaných plateb.**~~ **ROZHODNUTO 3. 12. 2026:** Plugin strhává automaticky jen u Comgate a ČSOB. Pays, ThePay a GP webpay/Fio používají režim připomínky. **Změna 3. 12. 2026:** ThePay strhává plugin přes pravidelné předplatné (bod 79). Měsíční dary ČSOB zůstávají vypnuté (přepínač, výchozí vypnuto), dokud se `oneclick/init` neověří v sandboxu. **Provedeno (část 1 a 2):** `ReminderScheduler` (připomínka X dní před termínem, podepsaný odkaz `/pay/{dar}`, zmeškané měsíce, ukončení po limitu), Comgate strhává přes `recurring.json`, Pays je v režimu připomínky, přepínač „ČSOB: měsíční dary (OneClick)“ v **Nastavení → Měsíční dary**. Testy: `PendingAndReminderTest`, `CzechGatewaysTest`.
78. ~~**Soukromé klíče.**~~ **ROZHODNUTO 3. 12. 2026:** Obě možnosti: šifrovaně v administraci i cesta k souboru v konstantě. Administrace ukazuje jen otisk klíče. **Provedeno:** `KeyStore` (konstanta `DCZ_<NÁZEV>_FILE` s cestou k souboru má přednost, jinak šifrované úložiště nebo konstanta `DCZ_<NÁZEV>`), soubor se čte jen do 16 KiB a jen ve formátu PEM, administrace ukazuje otisk SHA-256 a nikdy klíč. Testy: `RsaKeyTest`.
79. ~~**ThePay.**~~ **ROZHODNUTO 3. 12. 2026: odloženo.** ~~Adaptér se nestaví.~~ **Změna 3. 12. 2026:** vlastník dodal oficiální specifikaci OpenAPI (`docs/vendor/thepay/openapi.yaml`). **Provedeno:** `ThePayGateway` podle specifikace (ne podle SDK): podpis `Signature`/`SignatureDate`, platba s `uid` = veřejné ID daru, notifikace GET s povinným načtením detailu platby, stav, refundace, metody načítané z API, měsíční dary přes `subscription.type=regular` (endpoint v2, strhává plugin, odpověď 202 a `parent.recurring_payments_available`), logování hlavičky `Deprecated`. Testy: `ThePayGatewayTest`. Body k ověření jsou v bodě 86.
80. ~~**Opuštěné dary a čekající platby (body 32 a 69).**~~ **Provedeno:** úloha „Kontrola nedokončených plateb“ každých 5–15 minut ověří dotazem na stav platby staré 5 minut až 48 hodin, po nastavené době (výchozí 24 h) označí nezaplacené jednorázové a první měsíční platby jako opuštěné (pod zámkem daru, takže souběžná platba vyhraje), bez e-mailu dárci. Pozdější zaplacení se zapíše. Řádek ve **Stavu systému**.

### Ověřeno v dokumentaci (3. 12. 2026)

81. **Pays.** Ověřeno podle integrační příručky Pays (verze 1.7): parametry platební brány, potvrzení na pozadí (HTTPS GET, odpověď 202 nebo 200, 20 opakování), výpočet `hash` = HMAC-MD5 ze spojených polí bez oddělovačů. Test `test_pays_hash_follows_the_manual` ověřuje řetězec `Data2Hash` z příkladu v příručce. **OVĚŘIT:** příručka neuvádí heslo k příkladu (`hash=78b0598b…`), takže samotnou hodnotu podpisu z příkladu nelze ověřit. Ověřit první testovací platbou.
82. **Comgate.** Ověřeno na apidoc.comgate.cz (REST v2.0, push notifikace, průběh platby): Basic autentizace, `payment.json` (pole, `code` 0, `transId`, `redirect`), stav `payment/transId/{id}.json`, push JSON s heslem a doporučením ověřit stav přes API, `recurring.json` (synchronní, min. 10 Kč) a `refund.json`. **OVĚŘIT** (`TODO(donate-cz)` v `ComgateGateway`):
    - kódy metod, které omezí stránku Comgate jen na karty nebo jen na bankovní tlačítka; plugin zatím posílá `method=ALL` pro obě skupiny;
    - HTTP stav odpovědi při aplikační chybě (plugin kontroluje kód v těle odpovědi v každém případě);
    - maximální délku `refId` (dokumentace ji neuvádí; plugin posílá číslo nejvýše 10 číslic);
    - zda je povolení IP adres u obchodu povinné pro volání API.

### Neověřeno lokálně

83. **OVĚŘIT – Pays, Comgate, GP webpay, Fio, ČSOB a ThePay end-to-end.** Toky pokrývají unit testy s nahraným HTTP klientem a podepsanými notifikacemi. Ověřit v testovacím obchodě: platbu kartou, zrušenou platbu, opakované doručení notifikace, refundaci (Comgate), u Comgate první a další měsíční platbu (testovací e-mail `recurring.cancelled@comgate.cz` vrací zrušenou opakovanou platbu). U GP webpay, Fio a ČSOB: platbu kartou v testovacím prostředí, zrušenou platbu, ověření stavu po návratu i bez něj (úloha kontroly), storno a částečnou refundaci, u ČSOB po zapnutí přepínače OneClick. U ThePay v demu: platbu kartou a bankovním převodem, notifikace (zpožděné nejméně o 60 s), refundaci, první a další měsíční platbu včetně demo scénářů v `description_for_merchant`.

84. **GP webpay a Fio.** Ověřeno podle dokumentace GP webpay (HTTP API a WS API): pořadí polí pro `DIGEST` a `DIGEST1` (test s řetězci z příkladu v dokumentaci), podpis SHA-1 RSA, `getPaymentStatus` a `processRefund` (podepsaný text `messageId|provider|merchantNumber|paymentNumber[|amount]`, odpověď `messageId|state|status|subStatus`), chyby jako SOAP Fault. **OVĚŘIT** (`TODO(donate-cz)` v `GpWebpayGateway`):
    - **ID poskytovatele Fio banky** – seznam ve WS API ho neuvádí; správce ho zadává ručně podle údajů od Fio;
    - odpověď `getPaymentStatus` neobsahuje částku; plugin bere částku z daru (podepsal ji ve `CREATE_ORDER`) – ověřit, že GP webpay nepovolí zaplatit jinou částku;
    - veřejný klíč GPE se vkládá jako PEM; ověřit, zda portál nabízí PEM přímo, nebo jen binární `.cer` (návod na převod je v `docs/GATEWAYS.md`).
85. **ČSOB.** Ověřeno podle wiki eAPI 1.9 (github.com/csob/paymentgateway): SHA256withRSA, pořadí polí `payment/init` (test s řetězcem z příkladu), odpovědi, `payment/process`, `payment/status`, `reverse` a `refund`, návrat `returnMethod`, stavy 4, 7 a 8 = zaplaceno. Veřejné klíče ČSOB jsou součástí pluginu. **OVĚŘIT** (`TODO(donate-cz)` v `CsobGateway`):
    - **pořadí podepsaných polí `oneclick/init`** – dokumentace nemá příklad; proto je OneClick vypnutý (přepínač `csob_recurring`, rozhodnutí 77);
    - kde je v podpisu odpovědi `payment/status` pole `statusDetail` (plugin zkouší obě varianty).
86. **ThePay.** Ověřeno podle oficiální specifikace OpenAPI (`docs/vendor/thepay/openapi.yaml`): podpis `sha256(merchant_id + heslo + SignatureDate)` (test s příkladem ze specifikace), tolerance času 20 s, povolené IP adresy, založení platby (200 = existující, 201 = nová, 409 = jiná data se stejným `uid`), notifikace GET (`project_id`, `payment_uid`, `type`) s doporučením načíst detail, stavy plateb, refundace (`available_amount`, odpověď 201), předplatné `regular` přes v2 (200 `paid`/`error`, 202 `waiting_for_confirmation`, `parent.recurring_payments_available`), hlavička `Deprecated`. **OVĚŘIT v demu** (`TODO(donate-cz)` v `ThePayGateway`):
    - **které metody předplatné opravdu podporují** – specifikace to říká jen štítkem `recurring_payments` („Subscription payments and saving authorization are available“); plugin pro první měsíční platbu vybere první metodu skupiny s tímto štítkem a dárci změnu metody nepovolí. Ověřit, zda štítek mají karta, Apple Pay a Google Pay a zda ho nemá žádný bankovní převod;
    - **interval `period` = 28 dní** – specifikace ho popisuje jako „minimum days between payments“; ověřit, od kterého okamžiku se počítá (zaplacení rodičovské platby, nebo předchozí platby) a že platba strhávaná v kalendářních měsících nebude odmítnuta;
    - **adresa platební stránky v demu** – specifikace uvádí jen `gate.thepay.cz`; plugin přijme jakoukoli adresu HTTPS na doménách `thepay.cz` a `thepay.eu`;
    - **opakovaná platba po vypršení** – nový pokus o zaplacení stejného daru pošle stejné `uid`; ověřit, co ThePay vrátí u vypršené platby (plugin čeká buď odkaz na platbu, nebo chybu);
    - chování demo hodnot `description_for_merchant` (`error_parent_invalid`, `waiting_for_confirmation_paid` aj.) – plugin do tohoto pole posílá `Donate CZ #<ID daru>`, demo scénáře je třeba vyzkoušet ručně.

## M6: Bankovní převod, QR platba a párování

### Rozhodnutí vlastníka 4. 12. 2026

87. ~~**Platnost tokenu Fio.**~~ **ROZHODNUTO 4. 12. 2026:** API platnost tokenu nevrací, proto ji správce zadá u tokenu ručně (nejvýše 180 dní). Plugin upozorní 14 dní a podruhé 3 dny před koncem platnosti (administrace i e-mail správci). V administraci zobrazuje trvalé upozornění, dokud správce token neobnoví. Odpověď HTTP 500 („neexistující nebo neaktivní token“) plugin oznámí stejně.
88. ~~**Formáty importu výpisů.**~~ **ROZHODNUTO 4. 12. 2026:** CSV (s mapováním sloupců), GPC (ABO) a camt.053. Soubor se zpracuje v paměti a neukládá se. U formátů bez jedinečného ID pohybu se duplicity poznají podle otisku z data, částky, VS, protiúčtu a zprávy.
89. ~~**Připomínka neuhrazeného převodu.**~~ **ROZHODNUTO 4. 12. 2026:** E-mail dárci po 7 dnech (lze vypnout), po 14 dnech dar přejde na „opuštěný“. Pozdější platba se přesto spáruje (rozhodnutí 18).
90. ~~**Měsíční dar trvalým příkazem.**~~ **ROZHODNUTO 4. 12. 2026:** Když platba se stálým VS nepřijde do 7 dnů po termínu, měsíční dar je „po splatnosti“ a dárce i správce dostanou e-mail. Po 2 zmeškaných platbách (stejné nastavení jako u režimu připomínky) se měsíční dar ukončí. E-mail o ukončení musí říct, že trvalý příkaz si dárce ruší sám v bance, a obsahovat odkaz na obnovení. Platba s jinou částkou je „nesoulad částky“ ke schválení správcem. Pozdní platba na ukončený měsíční dar se spáruje, přiřadí se k tomuto měsíčnímu daru a správce dostane upozornění.
91. ~~**Nespárovaný pohyb.**~~ **ROZHODNUTO 4. 12. 2026:** Správce ho přiřadí k existujícímu daru, nebo z něj vytvoří nový zaplacený dar do zvolené kampaně se jménem a účtem z výpisu. K takovému daru lze dodatečně doplnit e-mail a údaje dárce (kvůli potvrzení). Číslo protiúčtu se zobrazuje zkráceně a řídí se nastavenou dobou uchování.

### Ověřeno v dokumentaci (4. 12. 2026)

92. **Fio API bankovnictví** (oficiální příručka `API_Bankovnictvi.pdf`, verze 16. 10. 2025): adresa `https://fioapi.fio.cz/v1/rest/`, pohyby od posledního stažení `last/{token}/transactions.json`, zarážky `set-last-id` a `set-last-date`, token 64 znaků použitelný 5 minut po autorizaci a platný nejvýše 180 dní, nejvýše jeden dotaz za 30 s (jinak HTTP 409), HTTP 500 = neexistující nebo neaktivní token, 413 = víc než 50 000 pohybů, 422 = data starší 90 dní. Struktura JSON `accountStatement.info` a `transactionList.transaction[].columnN` (`{"value", "name", "id"}` nebo `null`). **OVĚŘIT:** tabulka v příručce uvádí datum pohybu (`column0`) jako `rrrr-mm-dd+GMT`, příklad v příručce má milisekundy od roku 1970; plugin přijme oba tvary.
93. **QR platba (SPAYD)** podle specifikace na qr-platba.cz: hlavička `SPD*1.0*`, povinné jen `ACC` (IBAN, nejvýše 46 znaků), `AM` nejvýše 10 znaků s tečkou a 2 desetinnými místy, `CC` 3 písmena, `MSG` nejvýše 60 znaků, `X-VS` nejvýše 10 číslic, `RN` nejvýše 35 znaků, hvězdička uvnitř hodnoty jako `%2A`, doporučená úroveň korekce QR kódu M. Generátor je ověřený testy proti normě ISO/IEC 18004 (Reed–Solomon z ukázkového příkladu „HELLO WORLD“ 1-M, formátové a verzní informace, struktura symbolu).

### Neověřeno lokálně

94. **OVĚŘIT – načtení QR platby v bankovních aplikacích.** Vlastní generátor QR kódu (bajtový režim, korekce M, verze 1–15) je ověřený nezávislým dekodérem jsQR 1.4.0 (vývojová závislost, není ve vydaném ZIPu): `npm run test:qr` dekóduje 180 kódů (všechny verze 1–15 s plnou kapacitou, binární data, řetězce SPAYD, všech 8 masek) a porovná bajty i verzi; běží i v CI. Zbývá před vydáním naskenovat QR z formuláře i z přílohy e-mailu aplikacemi několika bank (např. Fio, ČSOB, Česká spořitelna, KB, Air Bank) a ověřit účet, částku, VS a zprávu. Neověřené zůstává i chování bank u zprávy psané velkými písmeny bez diakritiky (plugin ji tak posílá kvůli kompatibilitě).

95. **OVĚŘIT – Fio API s reálným tokenem.** Párování pokrývají unit testy s odpověďmi podle příkladů z příručky. Ověřit s tokenem jen pro čtení na skutečném účtu: první stažení (bez zarážky), formát data `column0` (milisekundy, nebo `rrrr-mm-dd+GMT`), odpověď bez pohybů, HTTP 409 při dvou dotazech do 30 s, HTTP 500 po zneplatnění tokenu a vrácení zarážky přes `set-last-id`. Příručka uvádí token o 64 znacích, ale nepíše jeho znakovou sadu (příklady v příručce mají jen písmena a číslice a jsou kratší). Plugin proto přijme 32–128 písmen a číslic (`TODO(donate-cz)` ve `FioApiProvider::valid_token`). Postup: [`BANK-IMPORT-CHECKLIST.md`](BANK-IMPORT-CHECKLIST.md), kapitola 3.

96. **OVĚŘIT – formáty importu výpisů.** GPC je naprogramované podle dokumentu Fio „Struktura GPC formátu (pro elektronické výpisy)“ (https://www.fio.cz/docs/cz/struktura-gpc.pdf, přečteno 4. 12. 2026). Dokument neuvádí kódování textu. Plugin přijme UTF-8, jinak čte Windows-1250 (`TODO(donate-cz)` v `GpcParser`). Ověřit na výpisech jiných bank, protože některé banky údajně prohazují pořadí předčíslí a čísla účtu. Oficiální standard ČBA pro camt.053 se nepodařilo stáhnout. Umístění VS, SS a KS (`Refs/EndToEndId` ve tvaru `/VS…/SS…/KS…`, `RmtInf/Strd/CdtrRefInf/Ref`) je podle zveřejněných popisů, ne podle standardu (`TODO(donate-cz)` v `CamtParser`). Ověřit na skutečných výpisech camt.053 z ČSOB, KB, ČS, RB a Fio. Postup ověření a anonymizace: [`BANK-IMPORT-CHECKLIST.md`](BANK-IMPORT-CHECKLIST.md).


## M7: Potvrzení o daru

### Rozhodnutí vlastníka 4. 12. 2026

97. ~~**Jednotlivá a roční potvrzení.**~~ **ROZHODNUTO 4. 12. 2026:** Jednorázový dar, u kterého dárce o potvrzení požádal, dostane jednotlivé potvrzení hned po zaplacení. Měsíční dary dostanou jen roční souhrnné potvrzení. Roční potvrzení obsahuje jen zaplacené dary daného roku, které ještě nejsou na platném potvrzení, takže jeden dar nikdy není na dvou platných potvrzeních.
98. ~~**Vrácení daru po vystavení potvrzení.**~~ **ROZHODNUTO 4. 12. 2026:** Při úplném vrácení se potvrzení automaticky stornuje (`voided_at`). Při částečném vrácení se vystaví opravné potvrzení na zbylou částku a původní se stornuje. Dárce i správce dostanou e-mail. Potvrzení se nikdy nemaže.
99. ~~**Číslování.**~~ **ROZHODNUTO 4. 12. 2026:** Jedna řada pro jednotlivá, roční i opravná potvrzení, nastavitelný formát (výchozí `DAR-{YYYY}-{NNNN}`). Pořadové číslo začíná každý kalendářní rok od 1, rozhoduje rok vystavení.
100. ~~**Odesílání.**~~ **ROZHODNUTO 4. 12. 2026:** Jednotlivé potvrzení se vystaví a pošle e-mailem (PDF v příloze) hned po zaplacení. Roční se vystaví a pošlou automaticky v lednu. V nastavení lze přepnout na ruční odesílání.

### OVĚŘIT s daňovým poradcem (rozhodnutí vlastníka 4. 12. 2026: zůstává otevřené)

101. **OVĚŘIT – znění a náležitosti potvrzení.** Potvrzení obsahuje příjemce (název, sídlo, IČO), dárce (jméno nebo firma, adresa, IČO, datum narození, je-li uloženo), hodnotu a datum každého daru, předmět „peněžitý dar“, účel, místo a datum vystavení, podepisující osobu a volitelně obrázek razítka. Texty nad a pod údaji, nadpis a výchozí účel jsou upravitelné v nastavení. Výchozí účel „Podpora veřejně prospěšné činnosti příjemce“ (`TODO(donate-cz)` v `ReceiptService`) a celé znění musí schválit daňový poradce organizace (kap. 21 zadání). Podmínky odpočtu pro dárce (1 000 Kč nebo 2 %, strop 30 % pro roky 2024–2026) nejsou v kódu. Správce je zadá do pole „Informace pro dárce ve formuláři“.
102. **OVĚŘIT – datum narození dárce.** **ROZHODNUTO 4. 12. 2026:** Formulář nabízí volitelné pole „Datum narození (nepovinné)“ v údajích pro potvrzení. Pole zapíná nastavení „Zjišťovat datum narození“, které je ve výchozím stavu vypnuté (minimalizace údajů). Datum se ukládá k dárci, jen když dárce požádá o potvrzení a pole vyplní. Kontroluje se platné datum od roku 1900, ne v budoucnosti. Na potvrzení se vytiskne, je-li uložené. Daňový poradce má potvrdit, zda je u fyzických osob potřeba.
103. **OVĚŘIT – adresa na potvrzení.** Dárce se páruje podle e-mailu a uložené údaje se doplňují jen tam, kde chybí. Potvrzení proto použije adresu uloženou u dárce, ne adresu zadanou u posledního daru. Vystavené potvrzení si drží údaje z okamžiku vystavení (snímek). Po změně adresy správce vystaví „Opravné potvrzení“ s aktuálními údaji. Úpravu údajů dárce v detailu dárce přinese M8. Daňový poradce má potvrdit, že tento postup stačí.

### Rozhodnutí vlastníka 4. 12. 2026 (doplnění)

104. ~~**Ochrana souborů na serverech bez `.htaccess`.**~~ **ROZHODNUTO 4. 12. 2026:** Doporučené umístění je konstanta `DCZ_RECEIPTS_DIR` ve `wp-config.php` se složkou mimo webový kořen. Bez ní se použije `wp-content/uploads/donate-cz/private/receipts/` s ochranou `.htaccess` (Apache), `web.config` (IIS), `index.php` a náhodnými 32místnými názvy souborů. **Nástroje → Stav systému** má řádek „Složka potvrzení“ (`ReceiptStorageCheck`):
    - Složka mimo webový kořen je v pořádku.
    - Pokud je složka uvnitř webového kořene, plugin to skutečně vyzkouší: zapíše do ní dočasný soubor s náhodným obsahem, stáhne ho přes HTTP a smaže.
    - Když soubor jde stáhnout (server nečte `.htaccess`, například nginx), zobrazí se chyba.
    - Chybějící konstanta, složka v kořeni nebo zkouška, kterou nešlo provést, zobrazí varování.
105. ~~**Strauss 0.19.5.**~~ **SCHVÁLENO 4. 12. 2026:** Prefixování Dompdf (`bin/prefix-dependencies.php`) používá Strauss 0.19.5, protože novější verze ve Windows selhávají (nekonečná rekurze při hledání symbolických odkazů u kořene disku a chybné spojování cest). Skript navíc opravuje dva dynamické názvy tříd v php-font-lib, které Strauss nevidí. CI kontroluje, že `vendor-prefixed/` odpovídá `composer.lock`. Při aktualizaci Dompdf spustit skript a zkontrolovat test PDF s diakritikou.
106. ~~**Stažení potvrzení přes portál, ne samostatným odkazem.**~~ **SCHVÁLENO 4. 12. 2026:** Kap. 23.4 povoluje stahování PDF jen dárci s platnou session nebo uživateli s oprávněním. Odkaz `{receipt_link}` v e-mailu proto vede do dárcovského portálu (přihlášení jednorázovým odkazem) a PDF je zároveň v příloze e-mailu. Sloupec `token_hash` v `dcz_receipts` zůstává nevyužitý.
107. ~~**Roční potvrzení v lednu.**~~ **ROZHODNUTO 4. 12. 2026:**
    - Roční běh začíná v lednu od nastaveného dne („Roční potvrzení od“, výchozí 10. ledna, nastavitelné 1–31) podle časového pásma webu.
    - Při automatickém odesílání cron potvrzení za předchozí rok vystaví a odešle po dávkách.
    - Při ručním odesílání cron nic nevystaví, ale upozorní správce: jednou e-mailem (šablona „Správce: roční potvrzení čekají na vystavení“) a do dokončení i hláškou v administraci s odkazem na obrazovku Potvrzení.
    - Správce pak vystaví a odešle potvrzení tlačítky na obrazovce Potvrzení.
    - Opakované spuštění („Znovu projít rok“) nic nevystaví dvakrát.
108. ~~**Důvod storna.**~~ **ROZHODNUTO 4. 12. 2026:**
    - Správce při stornu vybere důvod ze seznamu: chybné údaje dárce nebo daru, omylem vystaveno dvakrát, platba není dar, dar vrácen mimo plugin, jiný. Bez důvodu a bez zaškrtnutého potvrzení se storno neprovede.
    - Volitelná krátká poznámka (nejvýše 200 znaků, jeden řádek prostého textu) se ukládá jen do auditního logu (`receipt.voided`) spolu s kódem důvodu.
    - Kód důvodu je i u potvrzení (`void_reason`). Dárce dostane jen obecnou větu podle kódu, poznámka se do e-mailu nedostane.

## M8: Reporty, dárci, ostatní shortcody

### Rozhodnutí vlastníka 4. 12. 2026

109. ~~**Anonymizace dárce s vystaveným potvrzením.**~~ **ROZHODNUTO 4. 12. 2026:** Dary a potvrzení se zachovají. Plugin hned smaže údaje, které potvrzení nepotřebuje (telefon, zprávy a věnování u darů, otisky IP, UTM, poznámky, štítky, přihlašovací odkazy, souhlas s marketingem). Jméno, adresa a e-mail zůstanou do konce archivační lhůty potvrzení. Potvrzení se nikdy nemažou automaticky; po skončení lhůty plugin upozorní správce a ten anonymizaci dokončí ručně. Teprve pak se anonymizují i snímky údajů na potvrzeních a smažou se PDF (upřesněno bodem 113). V evidenci zůstane číslo, rok a částka.
110. ~~**Jména ve veřejném seznamu dárců.**~~ **ROZHODNUTO 4. 12. 2026:** `[donate_donors]` zobrazí křestní jméno a iniciálu příjmení (např. „Jana N.“), u firmy její název. Dárce, který zaškrtl „Nezobrazovat mé jméno“, je „Anonymní dárce“. Žádný další souhlas se nesbírá.
111. ~~**Automatická anonymizace neaktivních dárců.**~~ **ROZHODNUTO 4. 12. 2026:** Ve výchozím stavu je vypnutá. Správce ji zapne v nastavení a zadá počet let od posledního daru. Postupuje se podle bodu 109.
112. ~~**Postup milníku M8.**~~ **ROZHODNUTO 4. 12. 2026:** Čtyři části:
    1. Dárci, nástroje GDPR a export CSV.
    2. Přehled a reporty s vlastními grafy SVG a widgetem nástěnky.
    3. Shortcody a bloky Gutenbergu bez build kroku.
    4. Předvolby vzhledu, živý náhled, šablony a vzhled e-mailů.

### Body 113–118 (rozhodnuto 4. 12. 2026)

113. **OVĚŘIT: archivační lhůta potvrzení o daru.** **ROZHODNUTO 4. 12. 2026 (výchozí chování), lhůta zůstává k ověření u daňového poradce:**
    - Plugin potvrzení nikdy nemaže automaticky.
    - Archivační lhůta je nastavitelná (1–50 let, výchozí 10 let). Počítá se od konce roku vydání posledního platného potvrzení v časovém pásmu webu. Příklad: potvrzení vydané v roce 2027 se archivuje do 31. 12. 2037.
    - Pokud má dárce jen stornovaná potvrzení, archivují se také.
    - Do konce lhůty má anonymizovaný dárce stav „omezen“: zůstane jméno, adresa a e-mail, vše ostatní se smaže hned (bod 109). To platí i pro žádost podle GDPR a pro automatickou anonymizaci neaktivních dárců (bod 111).
    - Po uplynutí lhůty plugin jen upozorní správce na Nástěnce a v seznamu Dárci (filtr „Zobrazit“).
    - Teprve když správce u dárce ručně zvolí Anonymizovat, smažou se osobní údaje i ze snímků na potvrzeních a smažou se soubory PDF. Číslo, rok a částka zůstanou.
    - Délku lhůty a okamžik, od kterého se počítá, musí potvrdit daňový poradce (zákon o účetnictví, daňový řád). V kódu je `TODO(donate-cz)` v `DonorPrivacy`.
114. ~~**Propojení dárců s účty WordPressu (spec 5, bod 4).**~~ **ROZHODNUTO 4. 12. 2026:**
    - Plugin pro dárce nezakládá účty WordPressu.
    - V M9 vznikne vlastní přihlášení do portálu nad tabulkou `dcz_donors`, odkazem nebo kódem z e-mailu.
    - Propojení s uživatelem WordPressu přijde později jako volitelná funkce.
115. ~~**Součet v seznamu dárců a v exportu jen v Kč.**~~ **ROZHODNUTO 4. 12. 2026 (schváleno):**
    - Sloupec „Darováno celkem“ i „Celkem (Kč)“ počítá jen ostré zaplacené dary v CZK, po odečtení vrácených částek.
    - Dary v jiných měnách ukazuje jen detail dárce, zvlášť podle měn.
    - Plugin kurzy nepřepočítává.
116. ~~**Hledání dárců podle textu (LIKE).**~~ **ROZHODNUTO 4. 12. 2026 (schváleno):**
    - Hledání dál používá `LIKE`.
    - Migrace 9 přidala index na příjmení dárce (`last_name`).
    - Index na e-mail už existoval. Variabilní symbol má jedinečný index u darů i u měsíčních darů.
    - Fulltext se doplní, až bude potřeba.
117. ~~**Neúspěšné platby podle příčiny (spec 11).**~~ **ROZHODNUTO 4. 12. 2026:**
    - Každý neúspěšný dar (selhal, zrušen, opuštěn), jednorázový i měsíční, má uložený důvod. Sloupce `failure_code` a `failure_message` přidala migrace 9.
    - **Kód** má nejvýš 64 znaků `a-z0-9_.-`. Skládá se z brány a jejího stavu nebo důvodu, např. `gopay_canceled`, `gopay_timeouted`, `csob_status_6` nebo `stripe_expired_unpaid`. U PayPalu je to `status_details.reason`, např. `paypal_payer_cannot_pay`.
    - Vlastní kódy pluginu jsou `not_started` (brána platbu nezaložila) a `not_paid_in_time` (opuštěný dar).
    - **Zpráva** je prostý text o nejvýš 200 znacích. Odstraní se z ní HTML a řídicí znaky. E-maily, adresy URL a řady 6 a více číslic (karta, účet, telefon) se nahradí zástupným textem. Údaje o kartě ani osobní údaje se tak neuloží.
    - Brány zatím zprávu neposílají, ukládá se jen kód. Pole pro zprávu je připravené.
    - Report dělí neúspěšné platby podle stavu, brány a důvodu. Detail daru důvod zobrazuje.
118. ~~**Pravidla výpočtu reportů.**~~ **ROZHODNUTO 4. 12. 2026 (schváleno):**
    - **Příjmy** jsou zaplacené a částečně vrácené dary v Kč podle data platby v časovém pásmu webu. Odečítají se vrácené částky, pokrytý poplatek se započítává, plně vrácené dary se nepočítají.
    - **Vrácení** se promítne do období platby, ne do období vrácení. Report to uvádí pod nadpisem.
    - Dary v jiné měně reporty nepočítají (bod 115).
    - **MRR** je součet částek aktivních měsíčních darů v Kč.
    - **Odchod (churn)** je počet zrušených v období děleno počtem aktivních na začátku období.
    - **Dokončení formuláře** jsou dary založené v období (bez automatických obnov), které byly zaplaceny.
    - Od verze s migrací 9 se každá změna stavu měsíčního daru zapisuje, ať ji způsobila brána, banka, správce nebo plánovač:
      - do `dcz_events` (brána `dcz`, typ `subscription.<stav>`, předchozí stav v poli `error`); tato tabulka se nečistí;
      - do auditního logu (`subscription.status_changed` s `from`/`to`).
    - Odchody tak půjde později počítat přesně z historie. Dnešní report je zatím odvozuje z data založení a zrušení.

### Část 4: vzhled, šablony a vzhled e-mailů (rozhodnuto 4. 12. 2026)

119. ~~**Kdo smí měnit vlastní CSS.**~~ **ROZHODNUTO 4. 12. 2026 (schváleno):**
    - Vlastní CSS smí měnit jen uživatel s oprávněním WordPressu `edit_css` (stejné jako u „Dodatečných CSS“). Na multisite ho má jen superadministrátor. Ostatní správci nastavení mění předvolby, vlastní CSS ale nevidí ani nepřepíšou.
    - Při uložení se z CSS odstraní `<`, HTML značky, `@import`, `expression(`, `javascript:`, `behavior:` a `-moz-binding`. Délka je nejvýš 20 000 znaků.
    - Při výstupu se CSS čistí znovu a z celého bloku stylů se odstraní každé `<`. Do stránky tak nejde vložit `</style>` ani jinou značku, ani když hodnotu do databáze zapíše něco jiného než stránka nastavení.
120. ~~**Písma.**~~ **ROZHODNUTO 4. 12. 2026 (schváleno):** Plugin žádná písma nestahuje (spec: žádné CDN ani externí fonty). Pole „Písmo“ přijme `inherit` (výchozí, písmo šablony) nebo názvy písem, např. `Georgia, serif`. Písmo musí načítat šablona webu.
121. ~~**Tmavý režim.**~~ **ROZHODNUTO 4. 12. 2026 (schváleno):** Ve výchozím stavu se tmavé barvy použijí jen uvnitř prvku s třídou `dcz-dark`. Volba „Podle nastavení systému návštěvníka“ (`prefers-color-scheme`) je volitelná. Kontrast tmavých barev si hlídá správce.
122. ~~**Logo v e-mailech.**~~ **ROZHODNUTO 4. 12. 2026 (schváleno):**
    - Logo se zadává adresou, bez výběru z knihovny médií.
    - Adresa se čistí funkcí `esc_url_raw()` jen s protokolem `https` a musí začínat `https://`. Jiné adresy (`http:`, `//…`, `data:`, `javascript:`) se zahodí. Při výstupu se adresa ověří znovu.
    - Nastavení doporučuje PNG nebo JPG o dvojnásobné šířce, než je nastavená šířka loga (např. 320 px pro 160 px). Upozorňuje, že SVG většina poštovních programů nezobrazí.
    - Logo má prázdný `alt` a e-mail musí dávat smysl i bez něj, protože mnoho programů obrázky blokuje. Odkazy a horní linka dostanou zvýrazňující barvu.
123. ~~**Kopie šablon v motivu.**~~ **ROZHODNUTO 4. 12. 2026 (schváleno):**
    - Každá šablona v `templates/` má v hlavičce `@version` (nyní `0.1.3`). Číslo se zvýší, kdykoli se šablona změní.
    - V M10 plugin porovná verzi kopie v `{motiv}/donate-cz/` s verzí šablony v pluginu a na stránce Nástroje → Stav systému upozorní na zastaralé kopie.
    - **HOTOVO v M10 (část 4):** řádek „Kopie šablon v motivu“ ve Stavu systému; kopie bez `@version` se bere jako zastaralá.

## M9: Page buildery, lokalizace, finalizace

### Rozhodnutí vlastníka 4. 12. 2026

124. ~~**Volitelné položky M9.**~~ **ROZHODNUTO 4. 12. 2026:** Z volitelných položek se dělá jen doplnění údajů firmy z ARES podle IČO. Nativní prvky Elementoru, Bricks a Divi a platba přímo ve stránce (Stripe Payment Element, inline GoPay a Comgate) se odkládají po vydání 1.0. Shortcode a blok Gutenbergu zůstávají plnohodnotnou cestou.
125. ~~**Minifikace (bod 35).**~~ **ROZHODNUTO 4. 12. 2026:** Vývojová závislost `esbuild`. Příkaz `npm run build` vytvoří soubory `*.min.js` a `*.min.css`, které se commitují. CI kontroluje, že odpovídají zdrojovým souborům. Plugin načítá minifikované soubory, při `SCRIPT_DEBUG` zdrojové. **Hotovo v M9, část 2:** `bin/build-assets.mjs`, `npm run build` a `npm run build:check` (krok v CI).
126. ~~**Přihlášení do portálu (bod 114).**~~ **ROZHODNUTO 4. 12. 2026:** E-mail pro přihlášení obsahuje jednorázový odkaz i šestimístný kód. Obojí platí 30 minut a jen jednou, počet pokusů o zadání kódu je omezený. **Hotovo v M9, část 3:** kód je vázaný na e-mailovou adresu a uložený jen jako klíčovaný hash. Nový e-mail nahradí předchozí kód. Přihlášení odkazem nebo kódem zneplatní oba. Po pěti chybných pokusech na adresu je kód zneplatněný; z jedné IP adresy jde zkusit nejvýše 20 kódů za 15 minut. Formulář pro kód se ukáže po odeslání e-mailu. Pokud správce text e-mailu upravil, musí do něj značku `{login_code}` doplnit sám.
127. ~~**Stránky poděkování a portálu (spec 18).**~~ **ROZHODNUTO 4. 12. 2026:** Plugin stránky nezakládá sám. Po aktivaci ukáže upozornění s tlačítkem „Vytvořit stránky“. Teprve po kliknutí založí stránky se shortcody a nastaví je v nastavení. **Hotovo v M9, část 3:** upozornění se ukazuje uživatelům, kteří smějí měnit nastavení pluginu a publikovat stránky. Tlačítko založí jen chybějící stránky (také když byla stránka smazána do koše) a jde skrýt odkazem „Už nezobrazovat“.
128. **Postup milníku M9.** Pět částí:
    1. Lokalizace: Polylang a WPML, e-maily v jazyce dárce, překlad názvu role (bod 21).
    2. Výkon: minifikace (bod 125) a přepočet souhrnů dárců (bod 49).
    3. Portál s kódem (bod 126), tlačítko pro vytvoření stránek (bod 127), multisite.
    4. ARES podle IČO.
    5. Kontrolní seznam builderů, dokumentace, `readme.txt`, kontrola Plugin Check.
    Ruční kontrolu v Divi 4 a 5, Bricks a Elementoru musí udělat vlastník podle kontrolního seznamu. V tomto prostředí builderové nejsou k dispozici.

### Část 1: lokalizace

129. **OVĚŘIT – Polylang a WPML na skutečném webu.** Napojení je napsané podle veřejného API (Polylang: `pll_register_string`, `pll_translate_string`, `pll_get_post`, `pll_languages_list`, `pll_default_language`, filtr `pll_get_post_types`; WPML: `wpml_register_single_string`, `wpml_translate_single_string`, `wpml_object_id`, `wpml_active_languages`, `wpml_default_language`, soubor `wpml-config.xml`). Testy běží jen proti náhradním adaptérům, protože Polylang ani WPML tu nejsou nainstalované. Na zkušebním webu s oběma jazyky je potřeba ověřit: (a) překlad kampaně ukazuje přeložený název a stejný součet jako originál; (b) texty se objeví ve skupině „Donate CZ“ a jejich překlad se ukáže ve formuláři; (c) dar odeslaný z anglické stránky má v detailu jazyk `en_US` a poděkování přijde anglicky; (d) e-mail správci zůstane česky. V kódu `TODO(donate-cz)` v `includes/I18n/PolylangLanguage.php` a `WpmlLanguage.php`. **SCHVÁLENO 4. 12. 2026:** postup schválen. Ověření na skutečném webu zůstává otevřené (body 13–17 v `docs/BUILDER-CHECKLIST.md`).
130. **Překlad výchozích textů e-mailů.** Neupravené šablony e-mailů se překládají přes soubor `.po` pluginu (dárce dostane anglický text, pokud je jeho jazyk angličtina). Jakmile správce text šablony upraví, překlad do dalších jazyků musí doplnit v Polylangu nebo WPML; jinak dárce dostane upravený český text. Totéž platí pro souhlasy a text v patičce. **SCHVÁLENO 4. 12. 2026.**
131. **Multisite (spec 7, M9 část 3).** Každý web sítě má vlastní tabulky a vlastní nastavení. Při aktivaci pro celou síť se nainstaluje prvních 100 webů hned, ostatní při prvním požadavku. Nový web vytvořený v síti s aktivním pluginem se nainstaluje hned (`wp_initialize_site`). Při smazání webu WordPress smaže i tabulky pluginu (`wpmu_drop_tables`). Síťová správa (souhrny za všechny weby) je mimo rozsah. OVĚŘIT na skutečné síti: založení a smazání webu. **SCHVÁLENO 4. 12. 2026:** postup schválen. Ověření na skutečné síti zůstává otevřené (body 18–20 v `docs/BUILDER-CHECKLIST.md`).

### Část 4: ARES

132. **OVĚŘIT – ARES.** Napojení podle OpenAPI „ARES: REST API - veřejné“ verze 1.4 (`https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/v3/api-docs`): `GET /ekonomicke-subjekty/{ico}`, pole `obchodniJmeno` a `sidlo` (`nazevUlice`, `cisloDomovni`, `cisloOrientacni`, `cisloOrientacniPismeno`, `nazevObce`, `nazevCastiObce`, `psc`, `kodStatu`). Dokumentace neuvádí limity počtu dotazů, podmínky automatického používání ani přesnou podobu chyby pro neexistující IČO (plugin bere 404 i 400 jako „nenalezeno“). PSČ přichází jako číslo, plugin ho doplní nulami na pět číslic. Ověřit na stránce pro vývojáře ARES (v prohlížeči) a jedním skutečným dotazem. Funkce je ve výchozím stavu vypnutá (Nastavení → Potvrzení o daru → „Doplňovat údaje firmy z ARES“); z jedné IP adresy jde udělat nejvýše 20 dotazů za 10 minut, výsledky se ukládají na den. V kódu `TODO(donate-cz)` v `includes/Donors/AresLookup.php`. **SCHVÁLENO 4. 12. 2026:** postup schválen. Ověření skutečným dotazem zůstává otevřené (bod 23 v `docs/BUILDER-CHECKLIST.md`).

### Část 5: buildery, dokumentace, Plugin Check

133. **OVĚŘIT – Plugin Check.** Plugin Check (plugin z WordPress.org) potřebuje běžící WordPress, který tu není. Ručně jsem prošel jeho nejčastější nálezy: hlavička pluginu a `readme.txt` (krátký popis do 150 znaků, licence, `Requires`, `Stable tag`), textová doména `donate-cz`, žádné `eval`, `var_dump` ani `print_r`, `error_log` jen při `WP_DEBUG`, výstupy escapované (phpcs WordPress-Extra bez chyb), žádné CDN. Očekávaná upozornění, která nejsou chyba: hlavička `Update URI` a vlastní aktualizace z GitHubu (plugin není na WordPress.org), `load_plugin_textdomain()` (překlady jsou součástí pluginu), `base64_decode` při ověřování podpisů bran. Spusťte Plugin Check na zkušebním webu (bod 24 v `docs/BUILDER-CHECKLIST.md`) a výsledek zapište sem. **SCHVÁLENO 4. 12. 2026:** postup schválen. Spuštění Plugin Check zůstává otevřené (bod 24 v `docs/BUILDER-CHECKLIST.md`).
134. **Ruční kontrola builderů, jazykových pluginů a sítě webů.** Postup je v `docs/BUILDER-CHECKLIST.md` (Divi 4 a 5, Bricks, Elementor, Gutenberg, Polylang/WPML, multisite, nové funkce M9). Výsledky zapište do tabulky na konci souboru; chyby opravím v M10. **SCHVÁLENO 4. 12. 2026:** kontrolu provede vlastník podle kontrolního seznamu.
135. **Váha souborů pro návštěvníka.** Po minifikaci: `donate-cz.min.js` asi 17 kB, `donate-cz.min.css` asi 13 kB (před kompresí gzip). Test hlídá horní mez 24 kB a 16 kB. `Tested up to: 7.1` v hlavičce a v `readme.txt` je potřeba před vydáním 1.0 porovnat s aktuální verzí WordPressu. **SCHVÁLENO 4. 12. 2026:** meze 24 kB a 16 kB platí; `Tested up to` se porovná při přípravě vydání 1.0 (M10). **HOTOVO 5. 12. 2026:** nejnovější verze WordPressu je 7.1.5 (18. 11. 2026, wordpress.org/download/releases), hodnota `Tested up to: 7.1` odpovídá.

## M10: Aktualizace z GitHubu, zabezpečení a vydání 1.0

### Rozhodnutí vlastníka 4. 12. 2026

136. ~~**Podpisový klíč (bod 8).**~~ **ROZHODNUTO 4. 12. 2026:** Vlastník vygeneruje klíč skriptem `php bin/make-signing-key.php`, soukromý klíč uloží jako secret `DCZ_SIGNING_SECRET_KEY` v prostředí `release` a pošle jen **veřejný** klíč. Ten se vloží do pluginu. Updater odmítne každou aktualizaci bez platného podpisu Ed25519 a `release.yml` bude podpis vyžadovat.
137. ~~**CAPTCHA (bod 36).**~~ **ROZHODNUTO 4. 12. 2026:** Jen Cloudflare Turnstile. Skript se načte pouze při podezřelé aktivitě. Bez vyplněných klíčů Turnstile se při podezřelé aktivitě dočasně pozastaví vytváření nových plateb.
138. ~~**Verze 1.0.0.**~~ **ROZHODNUTO 4. 12. 2026:** Na konci M10 se verze zvedne na `1.0.0` (`bin/bump-version.php`) a připraví se sekce v `CHANGELOG.md`. Tag a vydání vytvoří vlastník po ručních kontrolách.
139. **Postup milníku M10.** Pět částí:
    1. Ochrana proti card testingu: Turnstile při podezřelé aktivitě, detekce vzorců, nouzový vypínač a automatické pozastavení plateb kartou, upozornění správci (kap. 23.2).
    2. Fronta webhooků v bezpečném režimu a opakované odeslání e-mailů (body 27, 46, 48).
    3. Ověřený updater: SHA-256 a podpis Ed25519, beta kanál, ETag, `DCZ_DISABLE_UPDATER`, `DCZ_GITHUB_TOKEN`, příznak bezpečnostní aktualizace, bez automatické aktualizace u MAJOR verze; povinný podpis v `release.yml` (kap. 22.3, 22.4).
    4. Audit log a upozornění správci (kap. 23.10), upozornění na zastaralé kopie šablon (bod 123), bezpečnostní testy ke všem řádkům tabulky 23.1 a průchod všemi endpointy podle rolí (kap. 23.11).
    5. `docs/SECURITY-CHECKLIST.md`, `docs/UPGRADE.md`, `SECURITY.md` (únik podpisového klíče), verze 1.0.0.

### Část 1: card testing

140. **Prahy ochrany proti card testingu.** Specifikace (kap. 23.2) prahy neuvádí, zvolil jsem tyto výchozí hodnoty: podezřelá aktivita = 3 neúspěšné ostré platby kartou z jedné IP adresy za hodinu, 10 na celém webu za hodinu nebo 5 různých e-mailových adres z jedné IP adresy za hodinu; automatické pozastavení plateb kartou po 20 neúspěšných platbách kartou za hodinu (nastavitelné, 0 = vypnuto). Upozornění správci chodí nejvýše jednou za hodinu pro každý druh. Pozastavení trvá, dokud ho správce neobnoví (nevypíná se samo). Testovací platby se nepočítají. Prosím o potvrzení nebo jiné hodnoty. **ROZHODNUTO 5. 12. 2026:** výchozí prahy jsou schválené a mají být nastavitelné v administraci. **Stav:** v administraci (Donate CZ → Ochrana plateb) je zatím nastavitelný jen práh automatického pozastavení (`card_auto_pause`). Prahy podezřelé aktivity (3 na IP, 10 na web, 5 e-mailů na IP) jsou pevné konstanty v `CardGuard` (`IP_FAILURES`, `SITE_FAILURES`, `IP_EMAILS`); ~~jejich přesun do nastavení zbývá udělat.~~ **HOTOVO 5. 12. 2026:** všechny tři prahy jsou nastavení (`card_ip_failures`, `card_site_failures`, `card_ip_emails`, nejméně 1) na obrazovce Ochrana plateb; výchozí hodnoty 3, 10 a 5 hlídá test.
141. **OVĚŘIT – Cloudflare Turnstile na skutečném webu.** Napojení podle dokumentace Cloudflare (server-side validation, client-side rendering, testing): `POST https://challenges.cloudflare.com/turnstile/v0/siteverify` s poli `secret` a `response`, skript `api.js?render=explicit`, `turnstile.render()` a `turnstile.reset()`. Testy běží proti náhradnímu HTTP klientovi. Na zkušebním webu ověřit s testovacími klíči Cloudflare (`1x00000000000000000000AA` / `1x0000000000000000000000000000000AA` vždy projde, `2x00000000000000000000AB` / `2x0000000000000000000000000000000AA` vždy selže): po třech neúspěšných platbách kartou z jedné IP se objeví ověření a po jeho vyřešení se formulář odešle. Pokud web používá Content-Security-Policy, musí povolit `challenges.cloudflare.com` pro skripty a rámce (dokumentace Cloudflare to na uvedených stránkách neuvádí). V kódu `TODO(donate-cz)` v `includes/Security/Turnstile.php`.

### Část 3: ověřený updater

142. **Hostitel pro stažení vydání.** Specifikace (kap. 22.3) povoluje hostitele `api.github.com`, `github.com` a `objects.githubusercontent.com`. Dokumentace GitHubu hostitele přesměrování neuvádí („API clients should handle both a 200 or 302 response“). Skutečný dotaz 4. 12. 2026 na veřejné vydání (GitHub CLI) přesměroval na **`release-assets.githubusercontent.com`**. Bez tohoto hostitele by každá aktualizace selhala, proto je v seznamu povolených hostitelů navíc (`ReleaseSource::ALLOWED_HOSTS`). Obsah balíčku chrání podpis Ed25519, ne hostitel. Prosím o schválení. **ROZHODNUTO 5. 12. 2026:** schváleno jen HTTPS a jen hostitelé GitHubu nutní pro stažení vydání `novlib/Donate-cz`. **Stav:** HTTPS je vynucené u každého kroku (bez jména, hesla a portu v adrese, nejvýše 3 přesměrování). Stahování začíná vždy na `https://api.github.com/repos/novlib/Donate-cz/releases/assets/{id}` a přesměruje na `release-assets.githubusercontent.com` (dříve `objects.githubusercontent.com`). Hostitele `github.com` updater nic nestahuje, používá ho jen jako odkaz na stránku vydání; podle rozhodnutí by měl ze seznamu `ReleaseSource::ALLOWED_HOSTS` vypadnout. **HOTOVO 5. 12. 2026:** `github.com` je ze seznamu odebrán; povolení jsou jen `api.github.com`, `release-assets.githubusercontent.com` a `objects.githubusercontent.com`. Test hlídá přesný seznam a odmítnutí HTTP.
143. ~~**Veřejný podpisový klíč (navazuje na bod 136).**~~ **HOTOVO 4. 12. 2026:** vlastník poslal veřejný klíč `mDvuK2dRjs/AAlAi2tZanqwI0602rOUCVjHCR1i66L8=` a soukromý uložil jako secret `DCZ_SIGNING_SECRET_KEY` v prostředí `release`. Klíč je v `ReleaseVerifier::PUBLIC_KEYS`; test hlídá, že tam zůstane platný. Místně ověřeno: balíček bez podpisu i s podpisem cizím klíčem `bin/verify-release.php` odmítne; celý řetězec (`sha256sum`, `bin/sign-release.php`, ověření) s odpovídajícím klíčem projde. Platný podpis vaším klíčem vznikne jen v GitHub Actions; první skutečná kontrola proběhne při prvním vydání (krok „Verify the signature with the key built into the plugin“). Původní text: Updater je hotový, ale v `ReleaseVerifier::PUBLIC_KEYS` zatím žádný klíč není, takže plugin **každou aktualizaci odmítne** a `bin/verify-release.php` v `release.yml` selže. Vložím ho, jakmile ho pošlete (výstup `php bin/make-signing-key.php`, řádek „PUBLIC key“). Verzi 1.0.0 nelze vydat bez něj: nainstalované weby by se jinak samy neaktualizovaly. V kódu `TODO(donate-cz)` v `includes/Updates/ReleaseVerifier.php`.
144. **Podrobnosti updateru.** (a) Bezpečnostní aktualizace se pozná podle nadpisu „### Security“ v poznámkách k vydání; ty `release.yml` bere z `CHANGELOG.md`, takže stačí zapsat opravu do sekce Security. (b) Ověřuje se jen nový formát vydání (`donate-cz-X.Y.Z.zip` + `.sig` + `.sha256`); starý soubor `donate-cz.zip` zůstává ve vydání kvůli updateru verzí 0.1.x, které podpis neověřují. (c) Updater posílá `X-GitHub-Api-Version: 2022-11-28`; dokumentace teď uvádí i verzi `2026-03-10`. OVĚŘIT, zda starší verze API zůstává podporovaná (stránka API versions na docs.github.com). (d) Podmíněný dotaz s ETag nespotřebuje limit dotazů jen s tokenem; bez tokenu platí limit 60 dotazů za hodinu na IP adresu, updater se ptá nejvýše jednou za 12 hodin. (e) Když GitHub u souboru uvádí `digest` (SHA-256), musí také souhlasit. V kódu `TODO(donate-cz)` u verze API v `includes/Updates/ReleaseSource.php`.

## M11: Moderní administrace (cíl: vydání 1.0.3)

### Rozhodnutí vlastníka 5. 12. 2026

Vlastník 5. 12. 2026 odsouhlasil rozdělení milníku a doporučení u bodů 145–151.

145. ~~**OVĚŘIT – WordPress 6.4 a `@wordpress/dataviews`.**~~ **ROZHODNUTO 5. 12. 2026:** když se verze rozcházejí, DataViews a `@wordpress/components` se přibalí do skriptu pluginu; minimum WordPressu 6.4 zůstává, i za cenu většího ZIPu. **OVĚŘENO 5. 12. 2026** (`package.json` větví `wordpress-develop` a registr npm): WordPress 6.4 obsahuje `@wordpress/components` 25.8.14, `@wordpress/element` 5.19, React 18.2.0 a DataViews vůbec ne (v jádře od 6.6, verze 2.0.5). `@wordpress/dataviews` 22.2.0 vyžaduje `@wordpress/components` ^45.1 a React ^18 || ^19. Přibalí se tedy DataViews, komponenty i `@wordpress/element`; z WordPressu se převezme jen React, `wp-i18n` a `wp-api-fetch`. WordPress 6.4 nemá ani skript `react-jsx-runtime` (od 6.6), takže se přibalí také. `@wordpress/scripts` 37.3 vyžaduje Node 22.22+ nebo 24.15+, CI přejde z Node 20 na Node 24.
146. **Sestavování skriptů administrace.** **ROZHODNUTO 5. 12. 2026:** `@wordpress/scripts` s buildem v CI; hotové soubory jsou jen ve vydaném ZIPu, ne v repozitáři. Mění se tím rozhodnutí z M9 (minifikované soubory v repozitáři) pro skripty nové administrace. Patří k tomu sestavování překladů JS (`.json` z `.po`). **HOTOVO 5. 12. 2026 (M11a):**
    - Výstup je ve složce `assets/app/`, ne `assets/build/`. Bezpečnostní seznam builderu ZIPu (`Dist_Builder::ALWAYS_EXCLUDED`) vylučuje každou složku `build/` a ten jsem oslabovat nechtěl.
    - `composer build-zip` bez sestavené aplikace skončí chybou. CI i `release.yml` ji sestavují v Node 24 z `package-lock.json`.
    - `@wordpress/scripts` 37 spouští testy JS přes Vitest, ne přes Jest. Jsou v `tests/js/` (`npm run test:js`).
    - Řetězce z JS kontroluje a do `languages/donate-cz-cs_CZ-dcz-admin-app.json` kompiluje `php bin/i18n.php`. Soubor je v repozitáři jako `.mo`.
    - Audit npm hlásil u nástrojů přibalených k `@wordpress/scripts`, které nepoužíváme (`markdownlint-cli`, `npm-packlist`, `katex`), zranitelnosti s nízkou a střední závažností. Řeší je `overrides` v `package.json` novějšími verzemi; `npm audit --audit-level=low` je čistý.
147. **Záložky.** **ROZHODNUTO 5. 12. 2026:** Nástěnka · Kampaně · Dary (podzáložky Jednorázové a platby / Měsíční dary) · Dárci · Bankovní převody · Potvrzení · Reporty · Nastavení · Nástroje. Bankovní převody jsou samostatná záložka (denní párování), ne pod Nástroji.
148. **Větve nastavení proti kap. 13.1 zadání.** **ROZHODNUTO 5. 12. 2026:** Obecné ← Obecné + Formulář + Pokročilé; Platby ← Platby + Bankovní převod; E-maily; Potvrzení; Vzhled; Bezpečnost ← Ochrana plateb + Soukromí a data.
149. **Staré stránky v PHP.** **ROZHODNUTO 5. 12. 2026:** každá se odstraní, jakmile ji nahradí nová; adresy `?page=` zůstanou kvůli záložkám v prohlížeči a odkazům v e-mailech.
150. **Graf na nástěnce.** **ROZHODNUTO 5. 12. 2026:** vlastní SVG bez knihovny, s textovou alternativou a přepínačem na tabulku.
151. **Screenshoty.** **ROZHODNUTO 5. 12. 2026:** generují se v CI jako artefakt; do `docs/screens/` se commitnou po schválení vlastníkem.
152. ~~**Design systém a drátěné modely (M11a).**~~ Návrh je na plátně „Donate CZ M11 – design systém a drátěné modely“: barvy převzaté z barevného schématu administrace (`--wp-admin-theme-color`), systémové písmo, mřížka 4 px, štítky stavu s ikonou a textem, drátěné modely Nástěnky a Darů. **SCHVÁLENO 5. 12. 2026:** platí i pro všechny další stránky (Kampaně, Dárci, Bankovní převody, Potvrzení, Reporty, Nastavení, Nástroje).

### M11a: design systém, záložky a nástěnka

153. ~~**Barva akcentu.**~~ **ZRUŠENO 5. 12. 2026** bodem 157. Zadání chce respektovat barevné schéma administrace. Proměnnou `--wp-admin-theme-color` ale WordPress mimo editor bloků spolehlivě nenastavuje, proto plugin bere zvýrazňující barvu schématu uživatele (`AdminAccent::SCHEMES` pro 9 schémat jádra, u schémat z jiných pluginů jejich třetí barvu). Barvu ztmaví, dokud bílý text na ní a ona na bílé nemají kontrast aspoň 4,5 : 1 (WCAG AA). Výchozí schéma zůstává beze změny (`#2271b1`); světlá schémata (Ectoplasm, Ocean, Coffee, Light, Sunrise) mají akcent tmavší než ve WordPressu. Prosím o potvrzení.
154. **Obsah původního přehledu.** Nová nástěnka obsahuje to, co chce zadání M11. Z původního přehledu (kap. 5, bod 1) se změnilo:
    - nespárované bankovní pohyby jsou upozornění s odkazem na Bankovní převody, jen pro uživatele s oprávněním spravovat dary;
    - převody čekající na platbu jsou v dlaždici Nevyřízené a neúspěšné platby;
    - průměrný dar je pod počtem darů;
    - **pět nejlepších kampaní měsíce už na nástěnce není**, zůstávají v Reportech.

    Widget na Nástěnce WordPressu se nemění. Má se tabulka kampaní na nástěnku vrátit?
155. **DataViews a styly v M11b.** **ROZHODNUTO 5. 12. 2026** bodem 157: seznamy na vlastních komponentách, bez DataViews a `@wordpress/components`. `@wordpress/dataviews` 22 a `@wordpress/components` 45 se přibalí (bod 145) i se svými styly. Ty používají třídy `components-…` a `dataviews-…`, ne předponu `dcz-`. Na WordPressu 6.4 se mohou krýt se staršími styly `wp-components` z jádra.
    - Doporučení: načíst je jen na obrazovkách seznamů pluginu, obalené pod `.dcz-ui`, kde PostCSS při sestavení přidá předponu selektoru. Vlastní třídy zůstanou jen `dcz-`.
    - Alternativa: seznamy bez DataViews, vlastní komponenty v design systému (víc kódu, menší ZIP).
    - Odhad velikosti: DataViews a komponenty přidají do `assets/app/` řádově stovky kB (minifikováno, před gzip).
156. **Ověření ve skutečném WordPressu.** Místně WordPress neběží, nástěnku jsem ověřil testy PHP, Vitest a sestavením ZIPu. Kouřový test v CI (všechny kombinace WordPress 6.4 a nejnovější, PHP 8.1–8.4, MySQL a MariaDB) teď kontroluje:
    - že nástěnka obsahuje kořen aplikace, její skript a záložky;
    - že trasa `admin/dashboard` s nonce vrací data;
    - že bez nonce nebo bez přihlášení vrací 401 nebo 403.

    Vzhled je potřeba zkontrolovat ručně nebo na screenshotech z M11d.
157. **Moderní vzhled nezávislý na WordPressu.** **SCHVÁLENO 5. 12. 2026** (varianta 2 i doporučení níže; nahrazuje bod 152 a ruší bod 153). Vlastník chce vzhled, který není vázaný na design WordPressu. Na plátně je varianta 2:
    - vlastní paleta se značkovou barvou `#4f35e0` (bílý text 7,2 : 1) a plochou `#f7f7fb`;
    - karty se zaoblením 14 px a jemným stínem, systémové písmo bez externích fontů;
    - navigace v podobě pilulek, plovoucí lišty pro hromadné akce a neuložené změny, boční panel s detailem daru.

    Dopady:
    - Barva se už neřídí barevným schématem uživatele, takže bod 153 odpadá (`AdminAccent` se odstraní).
    - Levé menu a horní lišta WordPressu zůstávají, plugin je nemůže bezpečně nahradit.
    - Upraví se jen styly (`admin-ui.css`) a záhlaví v `AdminShell`, logika a REST zůstávají.
    - Bod 155 platí dál: styly DataViews by se musely přestylovat do nového vzhledu, což mluví spíš pro vlastní seznamy bez DataViews.

    **Doporučení:** schválit variantu 2 a v M11b postavit seznamy na vlastních komponentách design systému.
158. **Nastavení v záložkách (M11c).** **SCHVÁLENO 5. 12. 2026.** Vlastník chce Nastavení › Obecné a Platební brány rozdělit do záložek. Návrh vychází ze skupin z bodu 148, druhá úroveň je řada záložek uvnitř stránky (přepíná se bez načtení stránky, adresa si záložku pamatuje v `#…`):
    - **Obecné:** Organizace · Formulář · Pokročilé;
    - **Platby:** Platební metody · Měsíční dary · Bankovní převod a párování · jedna záložka pro každou bránu (Stripe, GoPay, Comgate, ČSOB, GP webpay, PayPal, Pays, ThePay), u brány štítek Připojeno / Nenastaveno;
    - **E-maily:** jedna záložka pro každou šablonu;
    - **Potvrzení**, **Vzhled**: beze změny, jsou krátké;
    - **Bezpečnost:** Ochrana proti zneužití · Ochrana plateb · Soukromí a data.

    Uloží se celá stránka najednou, plovoucí lišta neuložených změn je vidět ze všech záložek a záložka s neuloženou změnou má tečku; záložka s chybou po uložení se otevře sama. **Doporučení:** schválit.
159. **Stripe „jedním kliknutím“ (M11c).** **SCHVÁLENO 5. 12. 2026:** poloautomatické propojení jedním klíčem a tlačítkem, bez OAuth a Stripe App. Ověřeno v dokumentaci Stripe (5. 12. 2026):
    - **Úplně automaticky to bez prostředníka nejde.** Propojení přes OAuth (Stripe Connect) vyžaduje platformu: vlastní účet Stripe autora pluginu a jeho server, přes který by šly platby všech webů. Navíc OAuth už nevrací klíče propojeného účtu a Stripe ho novým platformám nedoporučuje (https://docs.stripe.com/connect/oauth-reference, https://docs.stripe.com/connect/oauth-standard-accounts).
    - Druhá cesta je vlastní aplikace ve Stripe App Marketplace, která po instalaci vygeneruje omezený klíč; i tam ho ale uživatel musí zkopírovat (https://docs.stripe.com/stripe-apps/api-authentication/rak). Znamenalo by to publikovat a udržovat aplikaci u Stripe.
    - **Co jde bez prostředníka:** uživatel vloží jediný klíč (omezený `rk_…` nebo tajný `sk_…`) a klikne na **Propojit se Stripe**. Plugin pak sám:
      - ověří klíč a ukáže název účtu Stripe a zda smí přijímat platby (`GET /v1/account`);
      - vytvoří webhook s adresou webu a přesným seznamem událostí (`POST /v1/webhook_endpoints`); Stripe podpisový klíč `whsec_…` vrací jen při vytvoření (https://docs.stripe.com/api/webhook_endpoints/create), plugin ho rovnou uloží šifrovaně jako dosud;
      - pozná svůj starší webhook (podle `metadata`) a nahradí ho, aby nevznikaly duplicity; tlačítko **Odpojit** webhook smaže.
    - Odpadne ruční vytváření webhooku a kopírování `whsec_…`, kde se snadno udělá chyba. Akce bude jen pro `dcz_manage_settings` s nonce a klíč se nikdy nepošle do prohlížeče.
    - K ověření: přesný název oprávnění omezeného klíče pro webhooky (bod 44 – TODO); pokud omezený klíč webhook vytvořit nesmí, nápověda řekne, které právo přidat.

    **Doporučení:** poloautomatické propojení (jeden klíč + tlačítko) v rámci M11c; OAuth ani Stripe App ne. U ostatních bran je potřeba zvlášť ověřit, co jejich API umí; do té doby zůstává ruční nastavení s tlačítkem Kopírovat u adresy pro oznámení.

### M11b: seznamy

160. **Rozsah M11b oproti drátěnému modelu Darů.** **SCHVÁLENO 6. 12. 2026.** Nové jsou seznamy Dary (jednorázové), Měsíční dary a Dárci: vyhledávání, filtry, řazení, stránkování, export CSV a zrušení měsíčního daru. Oproti drátěnému modelu jsem záměrně neudělal:
    - **boční panel s detailem:** detail daru a dárce zůstává samostatná stránka v PHP (odkaz z data nebo jména). Jsou v něm otestované formuláře (vrácení platby, označení převodu, doplnění dárce, poznámky, sloučení, anonymizace) a háček `dcz_admin_donation_detail`, přes který se kreslí rámeček potvrzení. Přepis by znamenal nové trasy REST pro každou akci a nové riziko bez nové funkce;
    - **hromadné akce** (lišta „3 vybrané“): plugin je dnes nemá a zadání říká „nic nevymýšlej navíc“;
    - **Bankovní převody:** stránka je hlavně formuláře (token Fio, stažení, import výpisu, párování), zůstává v PHP v novém vzhledu.

    Všechny stránky v PHP mají nové styly přes třídu `dcz-screen` na `<body>` (jen stránky pluginu). **Doporučení:** ponechat takto; boční panel nebo hromadné akce případně jako samostatný požadavek po vydání 1.0.3.
161. **Adresy seznamů.** Filtry používají stejné parametry jako dřív (`s`, `status`, `mode`, `campaign`, `tag`, `due`, `orderby`, `order`, `paged`), aplikace je čte z adresy a při změně ji přepíše bez načtení stránky. Odkazy z e-mailů, kampaní a nástěnky (např. `?page=donate-cz-donations&campaign=7`, `?page=donate-cz-donors&donor=…`) fungují beze změny.

### M11c: nastavení a Stripe

162. **OVĚŘIT – oprávnění omezeného klíče pro webhooky.** Propojení Stripe jedním klíčem (bod 159) vypíše webhooky účtu (`GET /v1/webhook_endpoints`), svůj starší smaže a vytvoří nový (`POST /v1/webhook_endpoints`). Tajný klíč (`sk_…`) to smí vždy. U omezeného klíče (`rk_…`) jsem přesný název oprávnění v administraci Stripe v dokumentaci nedohledal; nápověda uvádí „Webhook Endpoints – zápis“. Když Stripe odpoví 403, plugin napíše, že klíč nesmí spravovat webhooky, a nabídne ruční nastavení. Ověřit na testovacím účtu a případně upravit text nápovědy (souvisí s bodem 44).
163. **Název účtu u omezeného klíče.** Plugin po propojení zobrazí název účtu Stripe z `GET /v1/account`. Omezený klíč ho číst nemusí; pak se propojení dokončí a název se jen nezobrazí. Nic se tím neblokuje, jen pro informaci.
164. **Rozdělení nastavení (provedení bodů 148 a 158).** Podzáložky Nastavení jsou: Obecné, Platby, E-maily, Potvrzení, Vzhled a Bezpečnost. Adresy `?page=` zůstaly:
    - Platby jsou na dřívější adrese Platebních bran (`donate-cz-gateways`);
    - Bezpečnost je na dřívější adrese Ochrany plateb (`donate-cz-protection`);
    - Potvrzení mají novou adresu `donate-cz-receipt-settings` a v levém menu WordPressu nově položku „Nastavení potvrzení“.

    Každá stránka ukládá jen svá nastavení, takže uložení jedné stránky nikdy nepřepíše jinou. Zaškrtávací pole se posílají i ve vypnutém stavu (skrytá hodnota 0). Stav platby kartou s tlačítkem Pozastavit je v Bezpečnosti nad záložkami, protože je to okamžitá akce, ne nastavení. Bez JavaScriptu se zobrazí všechny záložky pod sebou.

### Podetapy

- **M11a:** design systém, přechod na `@wordpress/scripts`, kostra stránky se záložkami, chráněný jmenný prostor REST, nástěnka.
- **M11b:** seznamy (dary, dárci, měsíční dary, potvrzení) s DataViews, detail daru.
- **M11c:** nastavení se stromovým menu, kartami a indikací neuložených změn.
- **M11d:** testy JS, e2e v Playwrightu, screenshoty, přístupnost, vydání 1.0.3.

### M11d: testy, snímky obrazovky a vydání

165. **Číslo vydání – ROZHODNUTO 6. 12. 2026.** Nová administrace vyjde jako **1.0.3**, ne 1.1.0. Sémantické verzování by pro novou funkčnost doporučovalo zvýšit minor verzi, rozhodnutí je ale na vlastníkovi projektu. Verze je nastavena skriptem `bin/bump-version.php`, tag vytvoří vlastník.
166. **Testy e2e a snímky obrazovky.** Nová úloha `e2e` v `.github/workflows/ci.yml` nainstaluje WordPress s MySQL 8.0 a ZIPem pluginu, vytvoří syntetickou kampaň a stránku s formulářem a spustí testy Playwright (`tests/e2e/`): záložky nastavení, uložení bankovního účtu, odmítnutí špatného klíče Stripe, dar převodem, seznamy, detail daru s označením platby a nástěnka, vše s kontrolou přístupnosti axe-core (WCAG 2.1 A a AA, bez závažných chyb). Lokálně proběhly 6. 12. 2026 proti MariaDB 10.11.10 (se svolením vlastníka, jen 127.0.0.1, testovací účet a databáze) a odhalily dvě chyby opravené ve verzi 1.0.3 (viz CHANGELOG). Snímky obrazovky v češtině se ukládají jako artefakt běhu (`e2e-screenshots-and-traces`), do repozitáře je zatím nedávám. **Doporučení:** vybrat snímky do `docs/screenshots/` a odkázat je z README.
167. **Plugin Check v CI.** Plugin Check (verze 2.2.0, v CI nově pevně zadaná) hlásil 86 chyb, většinou pravidla adresáře WordPress.org. Opravil jsem skutečné nálezy: ochranu `ABSPATH` hned za `namespace` v `Admin.php` a `Plugin.php`, nadbytečné `suppress_filters`, „Tested up to“ jen v `readme.txt` a přibalený JSX runtime z Reactu 18. Vynechané kódy jsou v `ci.yml` i s důvodem: aktualizace z GitHubu (bod 133), Turnstile (bod 137), zprávy výjimek (stejná výjimka jako v `phpcs.xml.dist`), `array_is_list()` (v PHP 8.1 nativní) a **anglický popis v `readme.txt`**. Popis je česky pro české správce webů; pravidlo o angličtině platí pro adresář WordPress.org, kde plugin není. **K rozhodnutí:** ponechat `readme.txt` česky (doporučuji), nebo ho převést do angličtiny a výjimku zrušit.

### Sjednocení rozhraní po 1.0.3 (větev fix/ui-consistency)

168. **Stav kampaně – ROZHODNUTO vlastníkem 6. 12. 2026.** Jediným zdrojem pravdy o tom, zda je kampaň zveřejněná, je stav příspěvku WordPressu (`post_status`). Tím se mění kap. 3.1 zadání: hodnota `draft` z vlastního pole kampaně zmizela. Pole se teď jmenuje „Příjem darů“ (`active`, `paused`, `completed`, `archived`; výchozí `active`). „Ještě nezačala“ (před začátkem) a „Ukončeno“ (po konci) se dál odvozují z dat začátku a konce. Migrace 11 převede uložené `draft` na `active`. Publikované kampaně se starým „Konceptem“ proto po aktualizaci začnou přijímat dary; upozorňuje na to CHANGELOG. „Dosažen cíl“ jako samostatný stav plugin nemá, cíl kampaň neukončuje. Pokud ho chcete, je to nová funkce k rozhodnutí.
169. **Záložka Kampaně v záhlaví – ROZHODNUTO vlastníkem 6. 12. 2026.** Záhlaví mělo záložku Kampaně v kódu (`AdminShell::tabs()`), ale ověřovalo oprávnění `edit_dcz_campaigns`, které žádná role nemá. Skutečné oprávnění je `dcz_manage_campaigns`, na které se mapují všechna oprávnění typu příspěvku. Záložka se proto nikomu nezobrazovala a na stránkách kampaní nebylo co zvýraznit. Teď ověřuje `dcz_manage_campaigns`: je mezi Nástěnkou a Dary a je zvýrazněná v seznamu i editoru kampaní. Test hlídá, že každá záložka ověřuje oprávnění, které plugin přiděluje.
170. **Odkaz štítku Testovací režim.** Zadání úkolu uvádí cíl „Nastavení → Platby (platební režim)“. Přepínač platebního režimu je ale v **Nastavení → Obecné → Organizace** (pole „Platební režim“); v Platbách je jen informační věta. Štítek proto odkazuje přímo na pole (`admin.php?page=donate-cz-settings#organization`). Pokud má přepínač být v Platbách, je to přesun pole v nastavení, k rozhodnutí vlastníka.
171. **`DCZ_ENCRYPTION_KEY` – formát a generátor.** Klíč je libovolný tajný text. Plugin ho spojí se solemi WordPressu a odvodí z něj klíč přes HMAC-SHA-256, takže kódování nehraje roli. Doporučený formát je 64 hexadecimálních znaků, minimum 32 znaků (kratší hlásí Stav systému jako varování). Generátor v Nástrojích vytvoří klíč na serveru (`random_bytes(32)`) při každém zobrazení stránky, jen pro uživatele s `dcz_manage_settings` a jen dokud konstanta chybí. Nikam ho neukládá ani nezapisuje do logu. Navazuje na bod 25. *Od verze 1.0.6 nahrazeno generátorem v prohlížeči, viz bod 178.*

### Stav platebních bran (větev fix/gateway-status)

172. **Formát klíče Stripe – OVĚŘIT.** Dokumentace Stripe (docs.stripe.com/keys, …/keys/restricted-api-keys) uvádí jen prefixy `sk_test_`, `rk_test_`, `sk_live_` a `rk_live_`. Znaky za prefixem ani délku nespecifikuje. Do 1.0.3 plugin přijímal za prefixem jen písmena a číslice. Klíč v jiném formátu se uložil a v poli se zobrazil maskovaně, ale brána se tvářila jako nenastavená a nepřijímala platby. Nově přijímá i `_` a `-`. Znaky jako `/` nebo `.` dál odmítá. Podpisový klíč webhooku musí začínat `whsec_`. V kódu je `TODO(donate-cz)` u `StripeGateway::valid_key()`.
173. **Stav záložek bran – ROZHODNUTO vlastníkem 6. 12. 2026.** Stav se počítá pro aktuální platební režim z údajů, které adaptér brány vyžaduje (`GatewayInterface::credentials()`), ať jsou uložené, nebo z konstanty ve `wp-config.php`. Zapnutí brány ve Způsobech platby stav neovlivňuje.
    - Připraveno: všechny údaje jsou vyplněné a mají očekávaný formát.
    - Nenastaveno: nic není vyplněné.
    - Částečně: cokoli mezi tím. Tooltip vyjmenuje chybějící údaje a údaje v neočekávaném formátu.

    Z téhož pravidla vychází `is_configured()`, tedy i platby a upozornění na Nástěnce. Upozornění „Není nastavená žádná platební brána“ nově nebere v úvahu bankovní převod: dřív vyplněný účet upozornění skryl, i když platba kartou ani bankovním tlačítkem nefungovala. Veřejný klíč ČSOB je součástí pluginu, proto se do stavu počítá, jen když chybí nebo je vadný.

### Složka potvrzení a menu (větev fix/receipts-dir)

174. **Kontrola `DCZ_RECEIPTS_DIR` – ROZHODNUTO 6. 12. 2026.** Na zkušebním webu hlásil Stav systému „Konstanta DCZ_RECEIPTS_DIR není nastavená“, ačkoli byla ve `wp-config.php`. Kontrola zjišťovala jen `defined()`, složku samotnou (existence, zápis, `open_basedir`) netestovala a upozornění na Nástěnce si výsledek pamatovalo 12 hodin bez ohledu na změnu `wp-config.php`. Hláška o chybějící konstantě vzniká, jen když PHP konstantu opravdu nevidí (`defined()` je false). Nejčastěji jde o překlep v názvu nebo řádek mimo načítaný `wp-config.php`; přesnou příčinu na zkušebním webu ověří nová hláška. Nově Stav systému rozlišuje: konstanta chybí (s cestou použité složky a konstantami s podobným názvem) / je prázdná nebo relativní / složka je mimo `open_basedir` / neexistuje / není zapisovatelná / je uvnitř webového kořene (zkouška stažením) / v pořádku. Každá hláška uvádí zjištěnou cestu. Mezipaměť upozornění je vázaná na hodnotu konstanty, `open_basedir` a verzi pluginu a Stav systému ji obnoví. Kontrola nikdy nevytváří složky (kromě ochranných souborů při zkoušce uvnitř webového kořene, jako dosud).
175. **Pořadí v levém menu – ROZHODNUTO vlastníkem 6. 12. 2026.** Nástěnka je v podmenu Donate CZ první, nad Kampaněmi, a hlavní položka „Donate CZ“ otevírá Nástěnku.
176. **Rozložení stránky E-maily – ROZHODNUTO vlastníkem 6. 12. 2026.** Tři záložky (Odesílatel a vzhled, E-maily dárcům, E-maily správcům) a v nich roletka s e-maily podle témat. Zobrazuje se editor jen vybraného e-mailu, bez JavaScriptu jsou vidět všechny. Témata jsou v `EmailsPage::groups()`; nový e-mail, který tam chybí, se zobrazí ve skupině „Ostatní“ a test na to upozorní.

### Aktualizace z GitHubu (větev fix/updater)

177. **Vynucená kontrola aktualizací – ROZHODNUTO 6. 12. 2026.** Zadání (kap. 22.3) určuje mezipaměť vydání asi na 12 hodin. Updater ji ale používal i při „Zkontrolovat znovu“ na stránce Nástěnka → Aktualizace, takže vydání zveřejněné po poslední kontrole (1.0.4 a 1.0.5 vyšly 6. 12. během pěti hodin po 1.0.3) se mohlo nabídnout až o 12 hodin později. Nově „Zkontrolovat znovu“ (`force-check=1` při `load-update-core.php`) a tlačítko ve Stavu systému pošlou dotaz hned, stále podmíněný přes ETag. Po odpovědi 403 nebo 429 se do času resetu limitu nepošle žádný dotaz. Běžná návštěva stránek mezipaměť neobchází. Na zkušebním webu ověří příčinu řádek Aktualizace ve Stavu systému.

### Generátor DCZ_ENCRYPTION_KEY (větev feat/key-generator)

178. **Klíč vzniká jen v prohlížeči – ROZHODNUTO 6. 12. 2026 (zadání vlastníka).**
   - Klíč vytváří `crypto.getRandomValues()` v `assets/js/admin.js`: 32 bajtů zapsaných jako 64 malých hexadecimálních znaků, tedy stejný formát jako doporučení v bodě 171 a `openssl rand -hex 32`. Server klíč nevytváří, nepřijímá ani neukládá (dosud `random_bytes(32)` při každém zobrazení stránky). Prohlížeč klíč neukládá a při opuštění stránky (`pagehide`) ho smaže z pole.
   - Generátor vidí jen uživatel s `manage_options` a jen dokud konstanta chybí. Dosud stačilo `dcz_manage_settings`.
   - Bez HTTPS se zobrazí varování. Generátor funguje dál, protože ochranu stejně nedává: kdo může měnit stránku po cestě, může změnit i skript.
   - Bez JavaScriptu stránka odkáže na `openssl rand -hex 32`.
179. **Jedno pravidlo pro všechny souhrny v administraci – ROZHODNUTO vlastníkem 6. 12. 2026.**
   - **Chyba:** u dárce s testovacím darem ukazoval seznam Dárci 0 darů, 0 Kč a poslední dar „—“, i když detail dar se stavem Zaplaceno ukazoval. Nuly byly i v souhrnu detailu, v seznamu Kampaně a na Nástěnce.
   - **Příčina:** souhrny dárce (uložené sloupce z bodu 49) se počítaly jen z ostrých darů. Seznam dárců četl tyto uložené sloupce, kdežto detail bral seznam darů přímo z tabulky. Kampaně, Nástěnka a Reporty počítaly jen dary v aktuálním režimu webu. Testovací dar tak dárci nikdy nepřibyl a po přepnutí do ostrého režimu zmizel i z kampaní a Nástěnky. Zpracování platby (`PaymentProcessor`) stav i háčky měnilo správně.
   - **Oprava (volba vlastníka „dotazem nad dary“):** seznam dárců, detail dárce, Nástěnka, Reporty a seznam Kampaně počítají souhrny dotazem nad tabulkou darů podle jedné třídy `DonateCZ\Domain\TotalsScope`. Uložené sloupce dárce už zdrojem čísel v administraci nejsou.
   - **Co se počítá:** jen dokončené dary (stav Zaplaceno nebo Částečně vráceno) v CZK. Částka = dar + dobrovolně uhrazený poplatek − vrácená částka, nejméně 0. Čekající, neúspěšné, zrušené, propadlé a plně vrácené dary se nepočítají, ale v detailu dárce a v seznamu Dary jsou vidět se svým stavem.
   - **Testovací dary – jak se rozhoduje:** přepínač **Zahrnout testovací dary** je v seznamu Dárci, v detailu dárce, na Nástěnce a v Reportech (tam nahradil volbu Ostré/Testovací). Výchozí stav se řídí režimem webu: v testovacím režimu jsou testovací dary zahrnuté, v ostrém režimu vynechané. Volba v adrese (`test=1` nebo `test=0`) má přednost. Seznam Kampaně přepínač nemá a řídí se jen režimem webu.
   - **Označení:** testovací dary se nikdy nesečtou s ostrými bez označení. Dar nese štítek **Test** (seznam Dary, detail dárce, poslední dary na Nástěnce). Součet, který testovací dary obsahuje, má štítek a počet: řádek dárce, sloupec Vybráno u kampaně, věta na Nástěnce a v Reportech a řádek „Započítané dary“ v detailu dárce.
   - **Přepočet:** tlačítko **Přepočítat souhrny** v Nástroje → Stav systému smaže uložené mezisoučty (mezipaměť Reportů, plnění kampaní) a znovu spočítá uložené sloupce dárců. Totéž proběhne automaticky jednou po každé aktualizaci pluginu.
   - **Beze změny (volba vlastníka):** veřejné plnění kampaně (shortcode a blok) dál ukazuje jen dary v režimu webu a vlastní vzorec z bodu 49, tedy nejvýše částku daru bez poplatku.
   - **Nový odznak:** v ostrém režimu ukazuje hlavička administrace zelený odznak **Online režim** se zelenou tečkou, protějšek oranžového „Testovací režim“.

## M12: Kampaně jako formuláře, add-ony bran (cíl: vydání 1.0.8)

### Rozhodnutí vlastníka 13. 12. 2026

Zadání je v `docs/donate-cz-pokracuj_v1.md` (9 bodů). Vlastník schválil plán ve fázích F1–F7 a k otázkám rozhodl:

- **Bod 7 (editace formuláře):** Donate CZ nestaví na SureDonation (zadání kap. 1 ho uvádí jen jako inspiraci). Bloky a anglické texty ze screenshotů („Make my donation anonymous“, „Subscription Plan“, „Donate Button“…) patří pluginu SureDonation, ne Donate CZ. Vlastník zvolil **vlastní blokový skladač formuláře** (fáze F7). Gift Aid (britská daňová úleva) navrhujeme vynechat, pokud ho vlastník nebude chtít.
- **Bod 5 (add-ony):** v jádru zůstává Stripe, PayPal a bankovní převod (QR a párování Fio). GoPay, Comgate, ThePay, Pays, GP webpay a ČSOB se přesunou do samostatných add-onů. Tím se mění kap. 1 a 7 zadání.
- **Bod 1 (shortcode):** jeden shortcode `[donate_cz_form id="a1b2c3"]` s ID formuláře, ne vlastní shortcode pro každou kampaň. `[donate_form campaign="…"]` funguje dál.
- **Bod 1 (Přijímá dary):** přepínač je v editaci formuláře. Kampaň přijímá dary, jen když je publikovaná **a zároveň** má přepínač zapnutý (doplňuje bod 168).

### F1: rychlé opravy

180. **Testovací dary rozhoduje režim webu – ROZHODNUTO vlastníkem 13. 12. 2026 (mění bod 179).**
   - Přepínač **Zahrnout testovací dary** zmizel z Nástěnky, Dárců (seznam i detail) a Reportů. V Darech zmizel filtr Ostré/Testovací.
   - **Pravidlo:** v testovacím režimu webu se všude ukazují a počítají jen testovací dary, v ostrém režimu jen ostré. Obojí se nikdy nesčítá. Platí pro Nástěnku, Dary, Dárce, Reporty, seznam kampaní i exporty CSV.
   - **Jedno místo v kódu:** třída `DonateCZ\Domain\TotalsScope` (`TotalsScope::for_mode()`). Režim se nikdy nebere z požadavku, ani u REST API a exportů: parametry `test` a `mode` server ignoruje. Starší odkazy s `test=1` tedy nic neprozradí.
   - **Filtr kampaně na Nástěnce:** volba „Všechny kampaně“ nebo jedna kampaň. Filtr ovlivní dlaždice, graf i tabulku Nedávné dary. Platí jen kampaň ze seznamu, jiné ID znamená všechny kampaně.
   - **Beze změny:** veřejné plnění kampaně (shortcode a blok) se řídí režimem webu jako dosud.
181. **Fio – Bankovní převod v Nastavení → Platby – ROZHODNUTO vlastníkem 13. 12. 2026.**
   - Položka „Bankovní převody“ zmizela z levého menu i z horních záložek.
   - Stránka se jmenuje **Fio – Bankovní převod**. Otevírá se v Nastavení → Platby přepínačem „Brány a způsoby platby / Fio – Bankovní převod“. Záhlaví ukazuje Nastavení → Platby.
   - **Adresa zůstala** (`admin.php?page=donate-cz-bank`), takže staré odkazy, záložky a odkazy v e-mailech fungují bez přesměrování.
   - **Oprávnění se nemění (volba vlastníka):** stránka dál vyžaduje `dcz_manage_donations`. Role Správce darů nemá přístup do Nastavení, ale stránku otevře z upozornění na Nástěnce (nespárované pohyby, token) a z detailu daru čekajícího na převod. Fio token dál spravuje jen uživatel s `dcz_manage_settings`.
182. **Barvy stavů – oprava.** Štítky stavů byly všude šedé. Starší `admin.css` měl vlastní pravidlo `.dcz-badge`, načítal se po `admin-ui.css` a přebil barvy. Pravidlo je pryč a `admin.css` se teď načítá až po `admin-ui.css`. Obrazovky v PHP (detail daru, detail dárce, Reporty) teď používají stejný štítek jako React (`DonateCZ\Admin\StatusBadge`): ikona + text, Zaplaceno zelená, Čeká oranžová, Selhalo červená, Vráceno modrá, Zrušeno šedá, podle designu M11 (varianta 2). Test hlídá, že se barvy v PHP a v Reactu shodují.

183. **Kampaň jako formulář – ROZHODNUTO vlastníkem 13. 12. 2026 (F2).** Každá kampaň je jeden darovací formulář. Má jedinečné ID formuláře (6 znaků a–z a 0–9, post meta `_dcz_form_id`) a shortcode `[donate_cz_form id="a1b2c3"]`. ID se přidělí při založení kampaně (už při „Přidat novou“), kopie kampaně dostane nové ID a existující kampaně ho dostanou migrací 12 (i kampaně v koši, aby měly shortcode po obnovení). Neznámé ID nikdy nezobrazí výchozí kampaň: návštěvník nevidí nic, redaktor vidí upozornění. Starý `[donate_form id="…"]` (číselné ID příspěvku) zůstává, `[donate_button]` a `[donate_progress]` se nemění. Shortcode je v editoru a ve sloupci seznamu kampaní s tlačítkem Kopírovat. Přepínač **Přijímá dary** v editoru nahradil výběr „Sbírka“: zapnutý = stav `active`, vypnutý = zvolený stav (pozastaveno, ukončeno, archivováno). Dary se přijímají jen u publikované kampaně se zapnutým přepínačem (`Campaign::accepts_donations()`); přepínač publikování nemění. Hromadné akce stavu v seznamu kampaní fungují dál.

184. **Štítky dárců – dokončeno (F3).** Štítky jsou vlastní interní označení dárců (např. pravidelný dárce, firma, VIP, newsletter, vyžaduje potvrzení); dárci je nikdy nevidí. Přiřazení: v detailu dárce (čárkami oddělený seznam, nabízí používané štítky) nebo hromadně v seznamu Dárci (výběr řádků → Přidat / Odebrat štítek, nejvýše 200 dárců najednou, jen aktivní dárci, štítky bez rozlišení velikosti písmen, nejvýše 20 na dárce). Hromadná změna je REST `POST /admin/donors/tags` s oprávněním `dcz_manage_donors` a REST nonce; audit `donor.tags_bulk` ukládá počet dárců a štítky, ne osobní údaje. Filtr: výběr ze všech používaných štítků s počtem dárců (přesná shoda, připravený LIKE), kliknutím na štítek v tabulce. Export: CSV dárců má sloupec Štítky a řídí se aktuálním filtrem.

185. **Šablona PDF potvrzení (F4).** Samostatná stránka `donate-cz-receipt-template` (skrytá v menu, otevírá se přepínačem v Nastavení → Potvrzení), oprávnění `dcz_manage_settings`, každá akce má nonce. Šablonu tvoří klíče nastavení `receipt_title`, `receipt_intro`, `receipt_footer`, `receipt_page_footer` (nový), `receipt_place`, `receipt_signatory`, `receipt_logo_image` (nový) a `receipt_signature_image`; ty se z Nastavení potvrzení přesunuly sem, údaje organizace se dál upravují v obecném nastavení a šablona je jen zobrazuje. Texty jsou prostý text (žádné HTML, žádný vlastní editor rozvržení – rozvržení PDF zůstává pevné, aby potvrzení vždy obsahovalo povinné údaje). Zástupné proměnné se ukládají do snímku potvrzení tak, jak jsou, a doplňují se při kreslení PDF ze snímku, takže překreslené potvrzení vypadá stejně; dosazené hodnoty se escapují. Vydaná potvrzení si ponechávají své texty, opravné potvrzení použije aktuální šablonu. Náhled používá neuložené hodnoty formuláře a ukázková data, nic neukládá a má vždy vodoznak TEST – NEPLATNÉ, aby se nedal vydávat za platné potvrzení. Obnovit výchozí nastaví klíče šablony na výchozí hodnoty (údaje organizace nemění). Uložení i obnovení se zapisují do auditního logu bez hodnot.

186. **ROZHODNOUT – licencování placených add-onů (F5).** Návrh s porovnáním variant je v `docs/LICENSING.md`. Doporučení: vlastní prodejní web na WordPressu s Easy Digital Downloads + Software Licensing (ceny v Kč, české faktury, platba převodem, žádný podíl z obratu, tenký klient v pluginu bez cizího SDK). Alternativa je Freemius (merchant of record, řeší DPH, vyšší poplatek a jejich SDK v pluginu). Lemon Squeezy končí 31. 3. 2027, a proto nepřichází v úvahu. Po vypršení licence add-on dál funguje, jen nedostává aktualizace; platby a dary se kvůli licenci nikdy nevypnou. Otázky pro vlastníka: kapitola 9 dokumentu (varianta, co bude placené, tarify a ceny, DPH, způsob obnovy, doména). Kód licenčního klienta až po schválení (fáze L2–L3).

187. **Platební brány jako add-ony – ROZHODNUTO vlastníkem 13. 12. 2026 (F6a).**
   - **V jádru zůstávají** Stripe, PayPal a bankovní převod (QR + Fio). **Add-ony:** GoPay, Comgate, ThePay, Pays, GP webpay (profily `gpwebpay` a `fio`) a ČSOB.
   - **Repozitáře (volba vlastníka):** každý add-on má vlastní repozitář `novlib/donate-cz-<brána>` a vlastní vydání se stejnými assety jako jádro (`<slug>-X.Y.Z.zip`, `.zip.sig`, `.zip.sha256`), podepsané stejným klíčem Ed25519. Správce instaluje jen add-ony z katalogu (`DonateCZ\Addons\AddonCatalog`), nikdy z adresy zadané uživatelem; assety musí ležet v repozitáři add-onu.
   - **Přechod (volba vlastníka „Jen upozornění“):** jádro nic samo neinstaluje. Web s uloženými klíči brány (`<brána>_test_…` nebo `<brána>_live_…`; token Fio API se nepočítá) bez aktivního add-onu vidí upozornění s tlačítkem Nainstalovat a aktivovat. Riziko přijal vlastník: do instalace add-onu brána nepřijímá platby. Zmírnění: webhook známé brány bez add-onu vrací 503 + `Retry-After`, ne 404, aby brány notifikace opakovaly.
   - **Oprávnění:** každá akce správce má vlastní nonce, `dcz_manage_settings` a oprávnění WordPressu (`install_plugins`, `update_plugins`, `activate_plugins`). Instalace, aktivace a deaktivace se zapisují do auditního logu.
   - **API pro add-ony:** akce `dcz_gateways` dostává druhý argument `GatewayContext`; verze API 1. Licence: `LicenseGate` je zatím jen připravené místo (všechny add-ony zdarma, filtr `dcz_addon_license_status`); licence může omezit jen aktualizace, nikdy platby (bod 186).
   - **F6b:** hotovo, viz bod 188.

188. **Brány přesunuté do add-onů (F6b).**
   - Kód bran GoPay, Comgate, ThePay, Pays, GP webpay (i profil Fio) a ČSOB je odstraněný z jádra, stejně jako veřejné klíče ČSOB a specifikace ThePay (`docs/vendor/thepay`). Každá brána je teď v samostatném lokálním repozitáři vedle jádra (`../donate-cz-gopay`, `-comgate`, `-thepay`, `-pays`, `-gpwebpay`, `-csob`), každý s jedním commitem verze **1.0.0**.
   - **Beze změny chování:** třídy bran jsou přesunuté beze změny logiky. Mění se jen jmenný prostor (`DonateCZ\GoPay\GoPayGateway` atd.) a textová doména (`donate-cz-gopay` atd.) s převzatým českým překladem. ID bran, názvy klíčů a adresy notifikací zůstávají, takže uložené klíče a nastavení platí dál.
   - **Add-on:** hlavní soubor s hlavičkami `Requires Plugins: donate-cz` a `Update URI`, třída `Addon` registruje bránu přes `dcz_gateways` jen s `GatewayContext` API verze 1 a novější. Bez Donate CZ 1.0.8 add-on nic neregistruje a zobrazí upozornění.
   - **Testy:** testy bran se přesunuly do add-onů a běží nad testovací podporou jádra (`../Donate-cz` nebo `DCZ_CORE_DIR`). V jádru zůstaly testy sdílených částí: `Http/SoapXmlTest` (XXE) a `Admin/GatewayKeyFieldsTest` (pole s klíči, kap. 23.1). Ostatní testy jádra místo konkrétních bran používají testovací `ReminderGateway`.
   - **Každý add-on má** README s návodem k bráně (převzatý z `GATEWAYS.md`), CHANGELOG, phpcs, PHPUnit, `bin/build-zip.php`, `bin/i18n.php` a workflow `ci.yml` a `release.yml` (podepsané vydání stejným klíčem jako jádro z prostředí `release`).
   - **Úkoly pro vlastníka:** založit na GitHubu repozitáře `novlib/donate-cz-<brána>`, nahrát do nich lokální repozitáře, vytvořit prostředí `release` s tajemstvím `DCZ_SIGNING_SECRET_KEY` a vydat tag `v1.0.0`. Teprve potom půjde add-on nainstalovat z Nastavení → Platby → Add-ony. Body 57, 77, 79, 85 a 86 (ověření bran) platí dál pro kód v add-onech.

189. **Vlastní tvůrce formulářů – serverová část (F7a).** Rozhodnutí vlastníka ze 14. 12. 2026: interval jen měsíčně, popis kampaně do vlastního pole, převést všechny kampaně migrací, Gift Aid vynechat.
   - **Uložení:** formulář je v obsahu kampaně jako bloky `dcz-form/*` uvnitř obalu `dcz-form/form`. Jmenný prostor je jiný než u dosavadních bloků `donate-cz/*`. Při uložení kampaně (`save_post_dcz_campaign`) se bloky přečtou, očistí a uloží jako JSON do meta `_dcz_form`. Formulář se vykresluje a ověřuje jen z této meta, nikdy přímo z obsahu. Kampaň bez formuláře dostane výchozí formulář podle svého nastavení (`FormDefaults`), takže dosavadní vzhled zůstává.
   - **Povinné bloky:** částka, jméno, e-mail, platební metody, souhlas a tlačítko. Chybějící povinný blok se doplní na konec, zdvojené bloky se zahodí a tlačítko je vždy poslední. Vlastních polí může být nejvýš 30, bloků nejvýš 80.
   - **Bezpečnost (kap. 23.1):**
     - Každý atribut má vlastní pravidlo, neznámé atributy se zahazují. Texty jsou bez HTML, blok HTML prochází `wp_kses_post`, adresa obrázku smí být jen http/https.
     - Vlastní CSS smí obsahovat jen deklarace (bez `{}`, `<>`, `@`, `\`, `url()`, `expression()`, `var()` a komentářů). Platí jen pro svůj blok (`#id{…}`).
     - Regulární výraz pole (pattern) se ověřuje i na serveru celý (`^…$`, Unicode). Výraz, který nejde přeložit nebo používá pojmenované skupiny či speciální escape sekvence, se zahodí.
     - Server přijme jen pole, která formulář obsahuje: hodnoty jiných klíčů ignoruje a volitelné bloky (telefon, anonymita, věnování, úhrada poplatků, marketing, potvrzení) bez bloku nepřijme. Testy: `tests/unit/Forms/*`, `tests/js/frontend-form.test.js`.
   - **Hodnoty vlastních polí** se ukládají do nového sloupce `dcz_donations.form_fields` (JSON `{key, label, value}`, popisek v době daru, u výběru popisek volby). Ukazují se v detailu daru, v exportu CSV (sloupec „Pole formuláře“, chráněný proti vzorcům) a v exportu osobních údajů. Při anonymizaci dárce se mažou a měsíční dary je přebírají z prvního daru.
   - **Migrace 13** převede všechny kampaně ve všech stavech (i koš):
     - Dosavadní obsah přesune do meta `_dcz_description` (pole „Popis kampaně“, překládá se přes WPML), pokud je meta prázdná.
     - Do obsahu vloží výchozí formulář podle dosavadních voleb vzkaz/anonymita/věnování.
     - Opakované spuštění nic nemění. Obsah se zapisuje přímo do `wp_posts` (bez revizí a hooků) a mezipaměť příspěvku se vyčistí.
   - **Dál:** F7b editor bloků (bod 190), F7c volby bloků Částka a Způsoby platby, F7d dokončení a dokumentace (bod 192).

190. **Editor formuláře v Gutenbergu (F7b).**
   - **Bez sestavování:** skript `assets/js/form-builder.js` je čistý JavaScript nad globálními `wp.*`, stejně jako dosavadní `blocks.js`. Minifikuje se přes esbuild (`npm run build`). Definice bloků, ovládací prvky a všechny texty posílá PHP (`FormEditor::definitions()` → `window.dczFormBuilder`), takže překlady zůstávají v `.po` a seznam atributů má jediný zdroj (`FormFields`). Test hlídá, že editor zná přesně ty atributy, které server ponechá.
   - **Načítání:** skript se načte jen v editoru kampaně (`enqueue_block_editor_assets` + obrazovka `dcz_campaign`). Styl plátna (`assets/css/form-builder.css`) je `editor_style` obalového bloku, aby se dostal i do iframe editoru.
   - **Omezení bloků:**
     - V editoru kampaně se nabízejí jen bloky `dcz-form/*` (`allowed_block_types_all`) ve třech vlastních kategoriích.
     - Pole mají `parent` = obal, takže jinde vložit nejdou. Obal nejde vložit z nabídky (`inserter: false`), přichází jen ze šablony nové kampaně (`template` typu příspěvku) nebo z migrace.
     - Bloky s pevným významem jsou ve formuláři nejvýš jednou (`multiple: false`).
   - **Zámky:** obal má zámek přesunu i smazání, povinné bloky zámek smazání (atribut `lock` v šabloně i ve značkách z migrace). Server zámek nečte. Kdyby někdo povinný blok odemkl a smazal, server ho při uložení doplní na konec (bod 189).
   - **Náhled v editoru** je jen jednoduchý obrázek pole (popisek, rámeček, šířka, nápověda). Skutečný formulář vykresluje server. Blok HTML se v editoru ukazuje jako text, nikdy se nevkládá jako HTML.
   - **Volby kampaně** Povolit anonymní dary / vzkaz / věnování zmizely z meta boxu. Uložené hodnoty zůstávají a slouží jen výchozímu formuláři kampaně bez bloků.
   - **Bez živého náhledu:** kampaň není veřejný typ příspěvku, takže tlačítko Náhled v editoru není. Formulář je vidět na stránce se shortcodem po uložení kampaně (upozornění v obalovém bloku). Klasický editor (plugin Classic Editor) bloky neumí: obsah kampaně tam je jako text komentářů a formulář funguje dál podle uložené meta.

191. **Volby bloků Částka a Způsoby platby (F7c).**
   - **Jedno místo pravidel:** `FormOffer::of( $campaign )` spojí nastavení kampaně s volbami bloků. Čte ho renderer, konfigurace skriptu i validátor, takže server přijme přesně to, co formulář nabízí. Nevyplněná volba bloku = nastavení kampaně.
   - **Částky:**
     - Nabízená částka (z bloku nebo navrhovaná v kampani) se přijme vždy. Nejnižší a nejvyšší vlastní částka platí jen pro částku, kterou dárce napíše sám.
     - Minimum pro kartu (ochrana proti zkoušení karet, kap. 23.2) a limity platební metody platí vždy.
     - Bez nabízených částek se vlastní částka povolí sama.
   - **Pevná částka a částka z pole:** server je počítá sám a částku z požadavku ignoruje.
     - Pole musí být vlastní pole typu Číslo nebo Výběr s celými korunami. Jinak se volba nepoužije a částku volí dárce.
     - U částky z pole platí nejnižší částka z bloku Způsoby platby.
   - **Typ platby:** jen jednorázově / měsíčně / obojí (rozhodnutí vlastníka z 14. 12. 2026: interval jen měsíčně). Volba bloku přebíjí nastavení Opakování v kampani.
   - **Ukončení po N platbách** využívá existující `installments_total` předplatného. Po poslední platbě je předplatné Dokončeno a plugin ho zastaví u brány (`dcz_subscription_completed`). Obnovení měsíčního daru dárcem (portál) převezme zbývající počet plateb.
   - **Název plánu** se posílá bráně jako popis měsíčního daru. Využije ho Stripe (název produktu). PayPal má pro měsíční dary sdílený plán a popis nepřebírá. Prázdný = „Dar: název kampaně“.
   - **Metody formuláře:** vybírají se z metod aktivních právě teď (i add-ony bran). Prázdný výběr = metody kampaně (Přepisy metod v nastavení kampaně), jinak volba bloku přebíjí kampaň.
   - **Mapování polí** jméno / e-mail / telefon zákazníka pro bránu není potřeba: tyto údaje mají ve formuláři vlastní pevné bloky (Jméno a příjmení, E-mail, Telefon) a brána je dostává vždy z nich.
   - **Obnovení měsíčního daru** z portálu dárce dál kontroluje částku podle nastavení kampaně (ne bloku). Formulář obnovení má jen pole částky.

192. **Dokončení formulářů z bloků (F7d).**
   - **Volby pevných bloků:** nápověda u všech pevných bloků s polem, šířka i u bloků Jméno a příjmení, Adresa, Věnování, Tlačítko Darovat a Obrázek. Výchozí zaškrtnutí jen u Anonymního daru, Úhrady poplatku a Potvrzení o daru (u potvrzení se pak rovnou ukážou jeho údaje). Souhlas a Souhlas s novinkami se předem zaškrtnout nedají ani přes uložená data: atribut se při uložení zahodí (GDPR, platný souhlas musí být aktivní).
   - **Chybová zpráva** bloku Jméno a příjmení platí pro obě pole, v prohlížeči i na serveru. Vzor vstupu a maximální délka u pevných polí nejsou: jméno a e-mail kontroluje server pevnými pravidly (délka podle sloupců tabulky).
   - **Hláška o automaticky uložené verzi:** migrace 13 přepsala obsah kampaní, takže starší automatické uložení (s původním popisem kampaně) by editor nabídl obnovit a obnovení by formulář přepsalo popisem. Migrace 14 proto smaže automatická uložení všech kampaní (revize zůstávají) a migrace nově nastavuje datum úpravy. Hlášku samotnou plugin neskrývá: u běžných neuložených úprav je užitečná.
   - **E2E:** `tests/e2e/11-form-builder.spec.mjs` založí v editoru novou kampaň, ověří šablonu a zámky bloků, přidá vlastní pole a vlastní částky a zkontroluje formulář na stránce. Spouští se v CI (lokálně jen podle podmínek pro MariaDB).
   - **Čeština:** všechny texty editoru a formuláře jdou přes překlady (kontroluje `php bin/i18n.php missing` v testech). Hlášky ze zadání („Payment“, „Make my donation anonymous“, „Subscription Plan“…) pocházejí z jiného pluginu, v Donate CZ mají české znění.

193. **CI pull requestu feat/m12 (14. 12. 2026) – čtyři chyby a jejich příčiny.**
   - **Skryté stránky nešly otevřít (skutečná chyba od F1, F4 a F6a).** `Admin::dashboard_first()` odebíral Fio – Bankovní převod, Add-ony a Šablonu potvrzení z `$submenu` na `admin_menu`. Kontrola přístupu ve `wp-admin/menu.php` (`user_can_access_admin_page()`) hledá nadřazené menu právě v `$submenu`; bez položky dostane prázdné, hledá háček `admin_page_<slug>` místo registrovaného `donate-cz_page_<slug>` a stránku zamítne. Teď se položky odebírají až na `admin_head` (`Admin::hide_pages()`), po kontrole a před vykreslením menu. Unit test pořadí hlídá, e2e test 05 otevírá všechny tři stránky.
   - **E2E testy 07 a 10 neodpovídaly rozhodnutím M12:** test 07 čekal 8 záložek bran (od F6b jsou české brány add-ony), test 10 přepínač „Zahrnout testovací dary“ (od F1 rozhoduje režim webu, bod 180). Testy jsou přepsané na nové chování a ověřují i to, že `test=0` v adrese nic nemění.
   - **Plugin Check:** WordPress 7.2 vyšel, `readme.txt` měl „Tested up to: 7.1“ a Plugin Check 2.2.0 to hlásí jako chybu `outdated_tested_upto_header`. Hlavička je 7.2, instalační testy na WP 7.2 procházejí.
   - **composer audit:** nové upozornění GHSA-9hpw-685q-356f (9. 12. 2026) na `composer/composer` < 2.11.4, vývojovou závislost Strausse. Aktualizováno na 2.11.4, nic jiného se v zámku nezměnilo.
   - **npm audit (krok JavaScriptových testů):** nová upozornění na `css-what` < 8.1.0 (10. 12. 2026) ve stavebních nástrojích (`svgo`, `cssnano` z `@wordpress/scripts`). Žádný nadřazený balíček zatím opravenou verzi nepovoluje, proto `overrides` na 8.1.0; `svgo` a `css-select` s ní fungují (sestavení, testy). Až nadřazené balíčky přejdou na 8.1+, override odstranit.
