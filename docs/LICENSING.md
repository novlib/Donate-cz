# Licencování Donate CZ a placených add-onů – návrh a doporučení

Stav: **návrh k rozhodnutí** (milník M12, fáze F5, 13. 12. 2026). Žádný kód; licenčního klienta napíšu až ve fázi, kterou vlastník schválí.

Ceny a podmínky služeb jsou podle veřejných zdrojů z prosince 2026. Jsou orientační, před rozhodnutím je ověřte na webech poskytovatelů (odkazy na konci). Přepočet měn: 1 USD ≈ 23 Kč, 1 EUR ≈ 25 Kč.

## 1. Shrnutí a doporučení

**Doporučuji variantu B: vlastní prodejní web na WordPressu s Easy Digital Downloads a rozšířením Software Licensing (EDD SL). Platby půjdou přes Stripe a faktury z českého fakturačního systému.**

Proč:

- **Zákazníci jsou české neziskovky a firmy.** Chtějí cenu v Kč, českou fakturu (daňový doklad) a často i platbu převodem. To vlastní obchod umí, Freemius jako zahraniční prodejce (merchant of record) ne nebo jen omezeně.
- **Žádný podíl z obratu.** Platí se roční licence EDD (Professional: 299,50 USD první rok, 599 USD obnova, ≈ 13 800 Kč/rok) a poplatky Stripe. Při stovkách licencí za rok je to levnější než Freemius (kapitola 3).
- **Tenký klient v pluginu.** EDD SL má jednoduché a dobře popsané HTTP API (`activate_license`, `check_license`, `get_version`). Klient v Donate CZ bude pár set řádků nad `wp_remote_post()`, bez cizího SDK a bez telemetrie. To odpovídá pravidlům projektu: žádné těžké SDK, žádné trackery.
- **Plná kontrola:** vlastní data zákazníků (GDPR), vlastní podmínky, vlastní upomínky a žádná závislost na tom, že poskytovatel skončí. Přesně to se teď děje s Lemon Squeezy.

Kdy zvolit **Freemius (varianta A)**: když nechcete řešit DPH, faktury a platby (vše dělá Freemius jako prodejce), prodáváte hlavně do zahraničí a smíříte se s vyšším poplatkem a jejich SDK v pluginu.

**Klient v pluginu bude oddělený od poskytovatele** (rozhraní `LicenseServer`). Přechod mezi variantami pak znamená vyměnit jednu třídu, ne přepisovat správu licencí.

## 2. Požadavky (bod 6 zadání)

| Požadavek | Jak ho návrh řeší |
|---|---|
| Licence pro Donate CZ i jednotlivé add-ony | Každý produkt (jádro Pro, add-on GoPay, Comgate …) má vlastní licenci. Volitelně balíček „všechny add-ony“ s jedním klíčem. |
| Roční předplatné, obnovy, upomínky | Licence platí 1 rok od nákupu. Obnova je automatická (Stripe předplatné) nebo ruční odkazem. E-maily 30 a 7 dní před koncem a v den konce, upozornění v administraci 30 dní předem. |
| Aktivace a deaktivace na doméně, limit webů | Aktivace je vazba licence na web. Limit podle tarifu (1 / 5 / neomezeně). Testovací domény (`localhost`, `*.local`, `*.test`, `staging.*`) se do limitu nepočítají. |
| Ověření licence a automatické aktualizace přes WP update API | Denní kontrola stavu. Aktualizace add-onů se vkládají do standardního mechanismu WordPressu (`pre_set_site_transient_update_plugins`, `plugins_api`). Balíčky jsou podepsané Ed25519 jako dnešní vydání jádra. |
| Správa licence v administraci | Nastavení → Licence: pole pro klíč, tlačítka Aktivovat a Deaktivovat, stav, datum konce, počet použitých webů, odkaz na obnovu. |
| Co po vypršení licence | Add-on **funguje dál**, jen nedostává aktualizace a podporu. Platby a dary se nikdy nevypnou. Upozornění v administraci nabídne obnovu. |
| Datový model a API | Kapitoly 5 a 6. |

## 3. Porovnání variant

| | **A. Freemius** | **B. Vlastní web + EDD Software Licensing** (doporučeno) | **C. Vlastní licenční server od nuly** | Lemon Squeezy |
|---|---|---|---|---|
| Kdo prodává (DPH, faktury) | Freemius jako merchant of record: řeší DPH po celém světě, fakturu vystavuje Freemius | Vy: české faktury, DPH podle vašeho stavu (plátce/neplátce) | Vy | **Končí:** platby přestanou 31. 3. 2027, náhrada Stripe Managed Payments licenční klíče neumí |
| Poplatky | 3,8 % + 0,50 USD, u WordPress produktů navíc 2,3 % (≈ 6,1 % + 0,50 USD) + poplatky platební brány (Stripe 2,9 % + 0,30 USD, u karet mimo USA o 1,5 % víc) | EDD Professional ≈ 13 800 Kč/rok (cena obnovy) + Stripe (karty z EHP ≈ 1,5 % + 0,25 EUR) + hosting prodejního webu | Stripe + hosting + vývoj a údržba | – |
| Měna, způsob platby | USD/EUR/GBP, karta, PayPal (**OVĚŘIT** podporu CZK) | Kč i EUR, karta, převod, faktura | dle vývoje | – |
| Licence, aktivace, limit webů | ano | ano | nutno naprogramovat | – |
| Aktualizace přes WP | ano (SDK) | ano (API `get_version`) | nutno naprogramovat | – |
| Kód v pluginu | Freemius SDK (velké, s volitelnou telemetrií, vlastní obrazovky) | tenký klient (≈ 300–500 řádků, náš kód) | tenký klient | – |
| Složitost zavedení | nízká (dny) | střední (1–2 týdny: web, produkty, faktury, klient) | vysoká (týdny až měsíce) | – |
| Závislost na poskytovateli | vysoká (platby, data zákazníků, SDK) | nízká (open-source plugin na vašem webu) | žádná | – |

### Modelový výpočet: 100 ročních licencí po 1 990 Kč (≈ 199 000 Kč za rok)

| | Freemius | Vlastní web + EDD SL |
|---|---|---|
| Podíl / licence nástroje | ≈ 6,1 % = 12 100 Kč + 100 × 0,50 USD ≈ 1 150 Kč | EDD Professional ≈ 13 800 Kč |
| Platební brána | ≈ 4,4 % + 0,30 USD ≈ 9 400 Kč | Stripe ≈ 1,5 % + 0,25 EUR ≈ 3 600 Kč |
| Ostatní | – | hosting a doména ≈ 2 000 Kč, fakturační služba (např. Fakturoid) ≈ 2 000–4 000 Kč |
| **Celkem** | **≈ 22 700 Kč (11,4 %)** | **≈ 21 400–23 400 Kč (≈ 11 %)** |

Při 100 licencích vycházejí obě varianty **podobně**. S rostoucím počtem licencí je vlastní web výrazně levnější, protože jeho náklady jsou převážně fixní. Při 300 licencích je to zhruba 30 000 Kč proti 68 000 Kč. U malých objemů (desítky licencí) je levnější Freemius. U vlastního webu ale počítejte s prací účetní a s vlastním časem na administrativu, viz kapitola 8.

### Proč ne C (vlastní server od nuly)

EDD SL dělá totéž a je odladěné tisíci prodejci. Vlastní server by přinesl jen práci navíc: platby, obnovy, upomínky, zákaznický účet, vrácení peněz. Smysl by dával jen při velmi specifických požadavcích, které tu nejsou.

## 4. Jak to bude vypadat pro zákazníka

1. Na prodejním webu (např. `donate-cz.cz`) si vybere add-on a tarif (1 web / 5 webů / neomezeně) a zaplatí kartou nebo převodem. Dostane fakturu a licenční klíč e-mailem i ve svém účtu.
2. Stáhne ZIP add-onu ze svého účtu, nebo ho nainstaluje přímo v **Nastavení → Platby → Add-ony** (fáze F6).
3. V **Nastavení → Licence** vloží klíč a klikne na Aktivovat. Web se zapíše do licence.
4. WordPress pak nabízí aktualizace add-onu jako u jiných pluginů.
5. 30 dní před koncem licence přijde e-mail a v administraci se objeví upozornění s odkazem na obnovu. Po konci licence add-on dál funguje, aktualizace se ale neinstalují.
6. Při stěhování webu zákazník licenci na starém webu deaktivuje, nebo web uvolní ve svém účtu na prodejním webu.

## 5. Datový model (licenční server)

V EDD SL už tyto tabulky existují. Kapitola slouží jako specifikace pro případ C a jako popis toho, co klient potřebuje znát.

- **product**: `id`, `slug` (`donate-cz-gopay`), `name`, `type` (core/add-on/bundle), `current_version`, `package_path`, `package_signature`, `requires_wp`, `requires_php`, `requires_core` (minimální verze Donate CZ), `changelog`
- **price_tier**: `id`, `product_id`, `name`, `site_limit` (1, 5, 0 = neomezeně), `price_czk`, `price_eur`, `period` (`year`)
- **customer**: `id`, `email`, `name`, `company`, `ico`, `dic`, `address`, `created_at` (osobní údaje jen pro fakturaci, GDPR)
- **license**: `id`, `key_hash` (SHA-256; klíč se ukazuje jen zákazníkovi), `key_prefix` (prvních 8 znaků pro podporu), `customer_id`, `product_id` (nebo bundle), `tier_id`, `status` (active / expired / disabled / refunded), `created_at`, `expires_at`, `site_limit`, `subscription_id` (Stripe)
- **activation**: `id`, `license_id`, `site_url` (normalizované: bez schématu a `www.`, malá písmena), `is_dev_site`, `activated_at`, `last_check_at`, `plugin_version`, `wp_version`, `php_version`
- **order / payment**: `id`, `customer_id`, `license_id`, `type` (new / renewal / upgrade), `amount`, `currency`, `invoice_number`, `paid_at`, `gateway`, `gateway_reference`
- **reminder_log**: `license_id`, `kind` (30d / 7d / expired), `sent_at`, aby se upomínky neposílaly dvakrát
- **download_log**: `license_id`, `product_id`, `version`, `site_url`, `at` (ochrana proti sdílení klíčů)

V pluginu Donate CZ (klient) se ukládá jen volba `dcz_licenses`, jedna položka na produkt:

```
slug => { key (šifrovaně přes Crypto, jako tajné klíče bran), status, expires_at, site_limit, sites_used, last_check_at, last_error }
```

## 6. API licenčního serveru

### Varianta B: EDD Software Licensing (existující API)

`POST https://<prodejni-web>/` s parametry `edd_action`, `license`, `item_id` (nebo `item_name`), `url`:

| Akce | Účel | Odpověď (zkráceně) |
|---|---|---|
| `activate_license` | Aktivace na webu | `success`, `license` (valid/invalid), `expires`, `site_count`, `license_limit`, `error` (expired / no_activations_left / …) |
| `deactivate_license` | Uvolnění webu | `success`, `license` (deactivated) |
| `check_license` | Denní kontrola stavu | `license` (valid / expired / inactive / disabled / site_inactive), `expires` |
| `get_version` | Informace o aktualizaci | `new_version`, `package` (dočasný odkaz ke stažení), `sections` (changelog), `requires`, `tested` |

Přesné názvy polí a chybové kódy ověříme v dokumentaci EDD SL při implementaci (**OVĚŘIT**, kapitola 20 zadání).

### Varianta C nebo vlastní tvar: REST API (návrh)

| Metoda a cesta | Tělo / parametry | Účel |
|---|---|---|
| `POST /v1/activations` | `key`, `product`, `site`, `versions` | aktivace (201), chyby 403 expired, 409 limit |
| `DELETE /v1/activations` | `key`, `product`, `site` | deaktivace |
| `GET /v1/licenses/status` | `key`, `product`, `site` | stav a expirace |
| `GET /v1/updates/{product}` | `key`, `site`, `version` | nová verze, changelog, podepsaný dočasný odkaz na balíček |
| `GET /v1/packages/{token}` | – | stažení ZIP (odkaz platí 1 hodinu) |

Všechna volání přes HTTPS, s omezením počtu pokusů (rate limit) podle IP a klíče. Odpovědi bez osobních údajů zákazníka.

## 7. Klient v pluginu Donate CZ (plán, zatím bez kódu)

- **Rozhraní `DonateCZ\Licensing\LicenseServer`** s metodami `activate`, `deactivate`, `status`, `update_info`. Implementace `EddLicenseServer` bude tenká nad `wp_remote_post()` s timeoutem 10 s. Případná `FreemiusLicenseServer` jen pokud se zvolí varianta A.
- **`LicenseManager`**:
  - ukládá klíče šifrovaně,
  - denní WP-Cron kontrola,
  - výsledek si pamatuje,
  - při nedostupném serveru drží poslední známý stav 14 dní (grace period), nikdy kvůli výpadku serveru nevypne funkce.
- **Aktualizace add-onů:** filtr `pre_set_site_transient_update_plugins` a `plugins_api`. Balíček se před instalací ověří podpisem Ed25519 (`upgrader_pre_download`), stejně jako dnes vydání jádra z GitHubu.
- **Obrazovka Nastavení → Licence:**
  - tabulka produktů s polem pro klíč, stavem, expirací a „použito 2 z 5 webů“,
  - tlačítka Aktivovat a Deaktivovat (nonce, oprávnění `dcz_manage_settings`, audit log bez klíče),
  - klíč se zobrazuje maskovaně (`ABCD1234…`).
- **Upozornění:** 30 dní před expirací a po ní, jen správcům nastavení, s možností skrýt.
- **Soukromí:** na server se posílá jen adresa webu, produkt, verze pluginu, WordPressu a PHP. Žádná data dárců, žádná telemetrie. Text pro zásady ochrany osobních údajů dodá plugin.
- **Co se nikdy nestane:** vypnutí platební brány, darovacího formuláře nebo přijímání darů kvůli licenci. Jde o peníze neziskovek. Bez platné licence se jen neinstalují aktualizace.
- **Testy:** falešný server (fixture odpovědí EDD), expirace, limit webů, výpadek serveru, podvržená odpověď, neplatný podpis balíčku, CSRF a oprávnění u akcí. Řádky tabulky hrozeb 23.1 se rozšíří o „podvržený licenční server / balíček“.

## 8. Plán implementace (návrh fází)

| Fáze | Co | Kdo | Odhad |
|---|---|---|---|
| L0 | Rozhodnutí o variantě, ceníku, tarifech a právní formě prodeje (plátce/neplátce DPH) s účetní | vlastník | – |
| L1 | Prodejní web: WordPress + EDD + Software Licensing, produkty a tarify, Stripe, napojení na fakturační systém, obchodní podmínky, GDPR | vlastník (+ pomoc s nastavením) | 1–2 týdny |
| L2 | Licenční klient v Donate CZ: `LicenseServer`, `LicenseManager`, obrazovka Licence, cron, upozornění, testy | Claude | 3–5 dní |
| L3 | Aktualizace add-onů z licenčního serveru, podpis balíčků, napojení na správce add-onů (F6) | Claude | 2–3 dny |
| L4 | Proces vydání add-onu: build ZIP, podpis, nahrání na prodejní web (GitHub Action do soukromého repozitáře) | Claude + vlastník | 1–2 dny |
| L5 | Zkušební provoz: testovací licence, stěhování webu, expirace, obnova | vlastník | 1 týden |

**Vztah k F6:** add-ony bran vzniknou ve F6 s rozhraním pro licenci připraveným, ale bez kontroly licence. Než bude L2–L3 hotové, budou se distribuovat stejně jako jádro (GitHub Releases), tedy zatím zdarma.

## 9. Otázky k rozhodnutí (vlastník)

1. **Varianta:** B (vlastní web + EDD SL, doporučeno), nebo A (Freemius)?
2. **Co bude placené:** jen add-ony bran, nebo i „Donate CZ Pro“ (např. skladač formulářů)? Jádro zůstává zdarma.
3. **Tarify a ceny:** 1 / 5 / neomezeně webů? Balíček všech add-onů? Sleva pro neziskovky?
4. **DPH a faktury:** jste plátce DPH? Prodej spotřebitelům v jiných státech EU má zvláštní pravidla (OSS). Doporučuji konzultaci s účetní (**OVĚŘIT**).
5. **Obnova:** automatická platba kartou (předplatné), nebo upomínka s fakturou na převod?
6. **Doména prodejního webu**, např. `donate-cz.cz`?

## Zdroje (stav prosinec 2026)

- Freemius – poplatky a merchant of record: <https://freemius.com/merchant-of-record/>, <https://freemius.com/blog/best-merchant-of-record-software-developers/>, <https://jnkplugins.com/blog/license-and-sell-wordpress-plugin/>
- Easy Digital Downloads – ceník (Software Licensing od tarifu Professional): <https://www.wpbeginner.com/solutions/easy-digital-downloads/>, <https://pluginsuggest.com/plugins/easy-digital-downloads/>, <https://licensemanager.at/license-manager-vs-easy-digital-downloads-software-licensing-which-is-better/>
- Lemon Squeezy – ukončení provozu 31. 3. 2027, Stripe Managed Payments bez licenčních klíčů: <https://www.tagada.io/blog/lemon-squeezy-shutting-down>, <https://licensemanager.dev/blog/stripe-managed-payments-vs-lemon-squeezy>, <https://www.swell.is/content/lemon-squeezy-pricing>
