# Zadání: WordPress plugin „Donate CZ“ (dárcovství pro české prostředí)

> Dokument je určen pro Claude Code. Je to jediný zdroj pravdy pro vytvoření pluginu. Čti ho celý, než napíšeš první řádek kódu. Kde dokument říká **OVĚŘIT**, nesmíš si parametry domýšlet: otevři oficiální dokumentaci (odkazy v kap. 20) a řiď se jí. Kde dokumentace chybí nebo si odporuje, založ v kódu `TODO(donate-cz)`, zapiš to do `docs/OPEN-QUESTIONS.md` a pokračuj dál, nehádej.

---

## 0. Jak máš pracovat

1. Na začátku v kořeni pluginu vytvoř `CLAUDE.md` se shrnutím konvencí z kap. 2, 3 a 15 a s odkazem na tento dokument (ulož ho jako `docs/ZADANI.md`).
2. Postupuj po milnících z kap. 19. Každý milník musí být po dokončení spustitelný, mít testy a nesmí rozbít předchozí milník.
3. Na konci každého milníku spusť `phpcs` (WordPress-Extra), `phpstan` (level 6) a unit testy. Výsledek stručně shrň (co funguje, co zbývá, co je v `OPEN-QUESTIONS.md`).
4. Neinstaluj těžké knihovny bez nutnosti. Pravidla závislostí jsou v kap. 2.
5. Žádné tajné klíče, hesla ani tokeny nikdy nepiš do repozitáře, testů ani logů.
6. Veškeré texty pro uživatele (admin i frontend) piš jako překladatelné řetězce. Zdrojový jazyk je angličtina, kompletní překlad `cs_CZ` dodej v `languages/` (kap. 16).
7. **Verzování a Git:** řiď se kap. 22 (sémantické verzování, Conventional Commits, CHANGELOG, GitHub Actions, podepsaná vydání, aktualizace z GitHubu). Do vzdáleného repozitáře nepushuj bez výslovného pokynu a nikdy nic, co by obsahovalo tajemství.
8. **Bezpečnost je součást každého milníku**, ne samostatný úkol na konec. Řiď se kap. 23. Pro každé opatření z tabulky hrozeb v kap. 23.1 napiš test a při dokončení milníku do shrnutí uveď, které hrozby jsou pokryty.

---

## 1. Cíl a rozsah

**Cíl:** vytvořit nový, samostatný WordPress plugin pro sběr darů (jednorázových i měsíčních), který:

- je přizpůsobený českému prostředí (CZK, české platební brány, QR platby, variabilní symbol, daňová potvrzení o daru),
- se do webu vkládá **shortcodem**, takže funguje v libovolném page builderu (Divi, Bricks, Elementor, Gutenberg, WPBakery, Beaver Builder a další) i ve výchozím editoru,
- má plnou administraci (kampaně, dary, dárci, předplatná, platební brány, e-maily, potvrzení, vzhled, reporty, nástroje),
- je responzivní, mobile-first a přístupný (WCAG 2.1 AA).

**Inspirace:** plugin SureDonation (suredonation.com). Přehled funkcí, které z něj přebíráme, je v příloze A. Nejde o kopii. Přebíráme rozsah a UX myšlenky, kód i texty píšeš vlastní.

### 1.1 Závazná rozhodnutí

| Téma | Rozhodnutí |
|---|---|
| Nový plugin | Ano, od nuly. Žádný import dat z jiných pluginů (GiveWP apod.) |
| Měna | Pouze **CZK (Kč)**. Částky ukládej jako celé číslo v **haléřích**. Měnu nedělej konfigurovatelnou, ale kód piš tak, aby šla přidat později (měna je sloupec v tabulkách) |
| Opakované dary | Pouze **měsíční** (interval `month`). Do datového modelu ale dej pole `interval`, ať jde později rozšířit |
| Platební brány | Stripe, PayPal, Pays, a dále brány z nabídky Toret.cz **bez Edenred**: GoPay, Comgate, Fio banka (brána), GP webpay, ThePay 2.0, ČSOB. Navíc **bankovní převod** s QR platbou a automatickým párováním |
| Daňová potvrzení | Ano, PDF potvrzení o daru pro odpočet od základu daně (kap. 10) |
| Párování bankovních převodů | Automaticky z bankovních výpisů/pohybů (kap. 7.10) |
| Vkládání | Shortcody jako primární způsob; Gutenberg blok jako tenký obal; nativní prvky pro Elementor/Bricks/Divi jen jako volitelný pozdější milník |
| Mimo rozsah | Import z jiných pluginů, více měn, peer-to-peer fundraising, Edenred, týdenní/roční opakování, WooCommerce integrace, multisite síťová správa |

---

## 2. Technické požadavky a architektura

### 2.1 Prostředí

- WordPress **6.4+** (testovat i na aktuální verzi), PHP **8.1+** (doporučeno 8.2+), MySQL 5.7+/MariaDB 10.4+.
- Povinná PHP rozšíření: `openssl`, `json`, `mbstring`, `curl` (nebo funkční `wp_remote_*`). Při aktivaci to zkontroluj a při nesplnění zobraz admin notice a plugin neaktivuj.
- Plugin musí fungovat bez WooCommerce a bez jakéhokoli jiného pluginu.
- Kompatibilita s Polylang a WPML (kap. 16), s běžnými cache pluginy (WP Rocket, LiteSpeed Cache, W3TC, WP Super Cache) a s Cloudflare.

### 2.2 Identita pluginu

- Název: **Donate CZ**, slug a složka: `donate-cz`, text domain: `donate-cz`.
- Hlavní soubor: `donate-cz.php`. PHP namespace: `DonateCZ\`. Prefix funkcí, hooků, voleb, tabulek a CSS tříd: `dcz_` / `dcz-`.
- Hlavička pluginu, verze a vydávání: kap. 22.1. Počáteční verze je `0.1.0` (před vydáním 1.0 se `MINOR` může lámat, vše zapisuj do changelogu).
- Autoloading přes PSR-4 (vlastní jednoduchý autoloader, **ne** nutně Composer na produkci).

### 2.3 Závislosti

- Preferuj **vlastní tenké klienty** přes `wp_remote_request()` pro všechny brány. Neinstaluj Stripe SDK, PayPal SDK ani SDK jednotlivých českých bran, jen pokud to není nezbytné (riziko konfliktu verzí s jinými pluginy).
- Výjimky povolené pouze s prefixováním jmenných prostorů (Strauss nebo PHP-Scoper): knihovna pro PDF (mPDF nebo Dompdf, musí zvládnout české znaky, font DejaVu Sans nebo Noto Sans přibalit) a případně knihovna pro QR kód. Podpis RSA řeš nativním `openssl_*`.
- Frontend JS: **vanilla JS (ES2018)**, bez jQuery a bez frameworku. Admin JS: vanilla + případně `wp.*` (wp.apiFetch, wp.i18n). Grafy v reportech: přibalený Chart.js (lokálně, žádné CDN).
- Žádné externí CDN, fonty ani trackery. Vše lokálně (GDPR).

### 2.4 Struktura souborů (doporučená)

```
donate-cz/
├─ donate-cz.php
├─ uninstall.php
├─ readme.txt
├─ CLAUDE.md
├─ docs/ (ZADANI.md, OPEN-QUESTIONS.md, GATEWAYS.md)
├─ includes/
│  ├─ Core/ (Plugin, Activator, Deactivator, Migrations, Container, Logger, Settings, Capabilities)
│  ├─ Domain/ (Campaign, Donation, Donor, Subscription, Receipt, Money, Status enums)
│  ├─ Repositories/ ($wpdb, prepared statements)
│  ├─ Payments/
│  │  ├─ GatewayInterface.php, GatewayRegistry.php, PaymentProcessor.php, NormalizedEvent.php
│  │  └─ Gateways/ (Stripe, PayPal, Pays, GoPay, Comgate, ThePay, GpWebpay, Csob, BankTransfer)
│  ├─ Banking/ (BankProviderInterface, FioApiProvider, CsvImporter, Matcher, Spayd, Iban)
│  ├─ Subscriptions/ (SubscriptionManager, Scheduler, Dunning)
│  ├─ Receipts/ (ReceiptService, PdfRenderer, Numbering)
│  ├─ Emails/ (Mailer, TemplateRegistry, SmartTags)
│  ├─ Frontend/ (Shortcodes, Renderer, Assets, Portal, Block)
│  ├─ Rest/ (DonationsController, WebhookController, PortalController, ProgressController)
│  ├─ Admin/ (Menu, Pages…, ListTables, Settings screens, Reports)
│  └─ Integrations/ (Polylang, WPML, Elementor, Bricks, Divi – volitelné)
├─ templates/ (přepisovatelné šablony, kap. 12.5)
├─ assets/ (css, js, img, fonts)
├─ languages/
└─ tests/ (unit, integration, e2e)
```

### 2.5 Princip platebních bran (nejdůležitější architektonické rozhodnutí)

Každá brána je **adaptér** implementující společné rozhraní. Zbytek pluginu (formulář, DB, e-maily, potvrzení) o konkrétní bráně nic neví.

```php
interface GatewayInterface {
    public function id(): string;                         // 'stripe', 'gopay', ...
    public function label(): string;
    public function features(): array;                    // ['one_time','recurring','refund','inline','test_mode', ...]
    public function methods(): array;                     // skupiny metod: card, wallet, bank_button, qr, paypal, transfer ...
    public function is_configured(): bool;
    public function settings_fields(): array;             // pro automatické vykreslení nastavení
    public function create_payment(Donation $d, PaymentContext $c): PaymentResult;       // redirect URL / inline data / chyba
    public function handle_return(\WP_REST_Request $r): ReturnResult;                    // návrat dárce z brány (NIKDY zdroj pravdy o zaplacení)
    public function handle_webhook(\WP_REST_Request $r): array;                          // vrací pole NormalizedEvent
    public function fetch_status(Donation $d): NormalizedEvent;                          // aktivní dotaz na stav u brány
    public function refund(Donation $d, ?int $amount_halere): RefundResult;
    public function create_subscription(Subscription $s, PaymentContext $c): PaymentResult;
    public function cancel_subscription(Subscription $s): bool;
}
```

Zásady, které platí pro všechny brány:

1. **Zdroj pravdy o zaplacení je výhradně server-to-server notifikace nebo aktivní dotaz na stav**, nikdy návratové přesměrování dárce v prohlížeči.
2. Všechny notifikace projdou jednou cestou `PaymentProcessor::process(NormalizedEvent)`, která zajišťuje: ověření podpisu (v adaptéru), **idempotenci** (tabulka `dcz_events`, unikátní klíč `gateway + event_id`), ověření částky a měny proti databázi, uzamčení záznamu proti souběhu (transakce nebo `GET_LOCK`), přechod stavového automatu, spuštění akcí (e-mail, potvrzení, hooky).
3. **Částku nikdy nebereš od klienta.** Server si ji vždy přepočítá z kampaně, předvolených částek a minimálních/maximálních limitů.
4. Pokud brána neposkytuje spolehlivou server-to-server notifikaci, doplň **cron kontrolu stavů** čekajících plateb (kap. 7.9).
5. Webhook URL mají tvar `/wp-json/donate-cz/v1/webhook/{gateway_id}`. Na adminu v nastavení brány je zobrazená celá URL s tlačítkem „Kopírovat“. Webhook endpointy vrací správné HTTP kódy podle požadavku dané brány (např. Pays chce 202 nebo 200) a nikdy nevracejí podrobnosti chyb navenek.
6. Každá brána má **testovací a ostrý režim** s oddělenými přihlašovacími údaji a viditelným označením testovacího režimu v adminu i na frontendu (nenápadný štítek „Testovací režim“ viditelný jen správcům).
7. Citlivé údaje (API klíče, tajné klíče, hesla, soukromé klíče) ukládej šifrovaně (kap. 14.2) nebo umožni definovat je konstantami ve `wp-config.php` (`DCZ_STRIPE_SECRET_KEY` apod.); konstanta má přednost před databází.

---

## 3. Datový model

Vlastní tabulky vytvářej přes `dbDelta()`, s verzovanými migracemi (`dcz_db_version`), prefix `{$wpdb->prefix}dcz_`. Všechny dotazy přes `$wpdb->prepare()`. Částky jsou `BIGINT UNSIGNED` v haléřích, měna `CHAR(3)` (výchozí `CZK`). Všechna data v UTC, zobrazuj v časovém pásmu webu.

### 3.1 Kampaň

Custom post type `dcz_campaign` (`public => false` pro archiv, zobrazení jen přes shortcody; volitelně zapnutelná veřejná stránka kampaně v nastavení). Meta pole:

- `type`: `general` | `emergency` | `annual` | `tribute` | `community` (mění texty a variantu vzhledu; viz příloha A),
- `status`: `draft` | `active` | `paused` | `completed` | `archived` (+ automatické ukončení po datu),
- `goal_type`: `amount` | `donations_count` | `none`; `goal_value`,
- `start_at`, `end_at` (volitelné), `show_progress`, `show_donor_count`, `show_days_left`,
- `suggested_amounts` (pole v haléřích, např. 200/500/1000/2000 Kč), `default_amount`, `min_amount`, `max_amount`, `allow_custom_amount`,
- `recurring`: `none` | `optional` | `forced_monthly` a `default_frequency` (jednorázově/měsíčně),
- `tax_receipt_enabled` (nabídnout potvrzení pro odpočet), `tax_receipt_purpose` (účel daru, text pro potvrzení),
- `allow_anonymous`, `allow_message`, `allow_dedication` (věnování, tribute),
- `payment_gateways_override` (volitelně omezit brány pro kampaň),
- `thank_you_page_id` / `thank_you_message`, `success_redirect_url`,
- `gallery/featured_image`, popis (běžný obsah CPT), `bank_account_override`.

Funkce: duplikace kampaně, hromadné změny stavu, řazení, rychlé statistiky ve výpisu (vybráno, cíl, %, počet darů, počet aktivních předplatných).

### 3.2 Tabulky

**`dcz_donors`**: `id`, `email` (index), `first_name`, `last_name`, `company`, `ico`, `dic`, `phone`, `street`, `city`, `zip`, `country`, `birth_date` (volitelné, pro potvrzení), `wp_user_id` (NULL), `status` (`active`|`anonymized`|`blocked`), `tags` (JSON), `marketing_consent` + `consent_at` + `consent_text_version`, souhrnné sloupce (`total_donated`, `donations_count`, `first_donation_at`, `last_donation_at`) přepočítávané při změně stavu daru, `created_at`, `updated_at`.

**`dcz_donations`**: `id`, `public_id` (UUID, nikdy nevystavuj autoincrement ID navenek), `campaign_id`, `donor_id`, `subscription_id` (NULL), `amount`, `fee_covered_amount`, `currency`, `status`, `type` (`one_time` | `recurring_initial` | `recurring_renewal`), `gateway`, `gateway_method`, `gateway_payment_id`, `gateway_extra` (JSON), `variable_symbol` (unikátní, 10 číslic), `is_anonymous`, `message`, `dedication_type`, `dedication_name`, `tax_receipt_requested`, `receipt_id` (NULL), `mode` (`live`|`test`), `ip_hash`, `utm` (JSON), `locale`, `created_at`, `paid_at`, `refunded_at`, `refunded_amount`.

Stavy daru: `pending` (čeká), `awaiting_transfer` (čeká na bankovní převod), `paid`, `failed`, `cancelled`, `abandoned` (nedokončeno po X hodinách, nastavitelné), `refunded`, `partially_refunded`. Povolené přechody drž v jednom stavovém automatu s testy.

**`dcz_subscriptions`**: `id`, `public_id`, `donor_id`, `campaign_id`, `amount`, `currency`, `interval` (`month`), `day_of_month`, `status` (`pending` | `active` | `past_due` | `cancelled` | `expired` | `completed`), `gateway`, `gateway_subscription_id`, `gateway_initial_payment_id`, `mode_of_renewal` (`gateway_native` | `gateway_merchant_initiated` | `reminder` | `bank_standing_order`), `installments_total` (NULL = neomezeně), `installments_paid`, `next_payment_at`, `failed_attempts`, `manage_token_hash`, `created_at`, `cancelled_at`, `cancel_reason`.

**`dcz_events`**: idempotence a audit notifikací: `id`, `gateway`, `event_id`, `event_type`, `payload_hash`, `status` (`processed`|`ignored`|`error`), `error`, `received_at`, `processed_at`. Unikátní klíč `(gateway, event_id)`.

**`dcz_receipts`**: `id`, `number` (unikátní), `type` (`single`|`annual`), `year`, `donor_id`, `donation_ids` (JSON), `total_amount`, `purpose`, `pdf_path` (relativní, mimo veřejně listovatelnou složku), `token_hash`, `issued_at`, `sent_at`, `voided_at`.

**`dcz_bank_transactions`**: `id`, `provider` (`fio`|`csv`|…), `account`, `external_id` (unikátní s `provider`+`account`), `booked_at`, `amount`, `currency`, `variable_symbol`, `constant_symbol`, `specific_symbol`, `message`, `counterparty_name`, `counterparty_account`, `status` (`matched` | `unmatched` | `amount_mismatch` | `ignored` | `duplicate`), `donation_id` (NULL), `raw` (JSON), `created_at`.

**`dcz_notes`**: poznámky k dárci/daru/předplatnému (`entity_type`, `entity_id`, `user_id`, `text`, `created_at`).

**`dcz_log`**: provozní log (úroveň, zdroj, zpráva, kontext JSON bez citlivých dat, `created_at`), automatické mazání starších než N dní (výchozí 30).

---

## 4. Platební bránu vybírá dárce podle způsobu platby

Dárci v ČR nevybírají „bránu“, ale **způsob platby**. UX tedy staví na skupinách metod:

- Platební karta, Apple Pay / Google Pay,
- Bankovní tlačítko (online převod z banky),
- QR platba,
- PayPal,
- Bankovní převod (ruční, s údaji a QR kódem, párování z výpisu),
- případně další metody, které brána nabízí (odložená platba apod. u darů **nenabízej**).

V nastavení je tabulka **„Směrování metod“**: pro každou skupinu metod správce zvolí, která aktivní brána ji obsluhuje (např. Karta a Apple/Google Pay → Stripe, Bankovní tlačítka → Comgate, PayPal → PayPal, QR → Pays). Pokud brána nabízí metody sama na své stránce (Pays, GP webpay, ČSOB), může správce zvolit režim „Zobrazit jedno tlačítko Zaplatit přes {brána}“.

Pro každou bránu a metodu nastavitelné: povoleno, pořadí, vlastní název a ikona, minimální a maximální částka, povolení pro měsíční dary, poplatek pro režim „dárce pokryje poplatky“ (procento + pevná částka v Kč).

---

## 5. Kampaně v administraci

Menu **Donate CZ** (ikona srdce, capability viz 14.1):

1. **Přehled** (dashboard): vybráno dnes/týden/měsíc/rok, počet darů, průměrný dar, aktivní předplatná a MRR (měsíční opakovaný příjem), top kampaně, poslední dary, čekající bankovní převody, nespárované bankovní pohyby, upozornění (neúspěšné platby, chybějící nastavení, expirující token banky).
2. **Kampaně**: seznam + editor (kap. 3.1), karta „Statistiky kampaně“ (průběh, trendy, poměr zaplacených/čekajících, tržby podle formuláře/stránky, týdenní přehled), duplikace.
3. **Dary**: tabulka s filtry (kampaň, stav, brána, metoda, typ, období, částka, režim live/test), hledání (jméno, e-mail, VS, ID platby), hromadné akce, detail daru (časová osa událostí, poznámky, tlačítka: označit jako zaplaceno u převodu, vrátit platbu, znovu odeslat e-mail, vygenerovat/odeslat potvrzení), **ruční přidání daru** (offline: hotovost, převod).
4. **Dárci**: seznam, detail (profil, historie darů, předplatná, potvrzení, poznámky, štítky, doživotní hodnota), sloučení duplicit, anonymizace, vytvoření/propojení WP uživatele (volitelné, výchozí vypnuto).
5. **Opakované dary**: seznam předplatných, detail, akce (zrušit, pozastavit, změnit částku, změnit den v měsíci u režimů, kde to brána umožňuje), historie plateb, neúspěšné platby.
6. **Bankovní převody**: nástěnka párování (kap. 7.10).
7. **Potvrzení o daru**: seznam, hromadné generování ročních potvrzení, odeslání, storno.
8. **Reporty**: kap. 11.
9. **Nastavení**: záložky (kap. 13).
10. **Nástroje**: log, stav systému (kontrola požadavků, cronu, HTTPS, délky klíčů, dostupnosti webhooků), export/import nastavení (bez tajných údajů), test e-mailu, test webhooku, mazání testovacích dat, GDPR nástroje.

Výpisy používej přes `WP_List_Table` nebo ekvivalentní výkonné řešení se serverovým stránkováním (počítej s desítkami tisíc záznamů). Exporty (CSV, UTF-8 s BOM pro Excel, oddělovač `;`) z libovolného filtrovaného výpisu, zpracování po dávkách přes AJAX při velkém objemu.

---

## 6. Dárcovský formulář (frontend)

### 6.1 Chování

- **Vícekrokový průvodce** (výchozí) i **jednokrokový** layout, přepínatelné v nastavení i atributem shortcodu:
  1. Částka a frekvence (jednorázově / měsíčně), předvolené částky jako velká klikací tlačítka, vlastní částka, živý souhrn.
  2. Údaje dárce (jméno, příjmení, e-mail; volitelně telefon, firma/IČO/DIČ, adresa; checkbox „Chci potvrzení pro odpočet z daní“ rozbalí povinné údaje potřebné pro potvrzení; checkbox „Darovat anonymně“; volitelná zpráva a věnování).
  3. Způsob platby (skupiny metod z kap. 4) a souhlasy.
  4. Přesměrování na bránu / zobrazení údajů k převodu s QR.
- Souhlas s obchodními podmínkami/zpracováním osobních údajů (odkaz na stránku zásad), samostatný nepředvyplněný souhlas s marketingem (volitelný). Texty a odkazy nastavitelné.
- **„Dárce pokryje poplatky“**: volitelný checkbox s přepočtem částky podle poplatků zvolené metody.
- Stránka poděkování/úspěchu a stránka selhání/zrušení, volitelně vlastní přesměrování; po návratu se stav ověří **aktivním dotazem** na bránu (ne podle URL parametrů).
- Validace na klientovi i **na serveru** (e-mail, částka v mezích, povinná pole, souhlasy). Chyby u pole, přístupně (`aria-describedby`, `role="alert"`).
- Zachování rozpracovaného formuláře při přepínání kroků; tlačítko Zpět.

### 6.2 Ochrana proti zneužití

- Honeypot pole + časová značka vyplnění (příliš rychlé odeslání = podezřelé).
- Rate limiting na endpointech pro vytvoření daru (podle IP hashe a e-mailu; hodnoty nastavitelné).
- Volitelná integrace **Cloudflare Turnstile**, hCaptcha nebo reCAPTCHA v3 (klíče v nastavení, výchozí vypnuto). Žádné trackery bez souhlasu.
- Ochrana před „card testing“: omezení počtu neúspěšných pokusů na IP/e-mail, blokace podle limitů, logování.
- **Kompatibilita s page cache:** do cachovaného HTML se nevkládá nonce ani citlivé tokeny. Formulář po načtení získá potřebný krátkodobý token z REST endpointu (`GET /wp-json/donate-cz/v1/session`, odpověď s `Cache-Control: no-store`). Požadavek na vytvoření daru je zabezpečený tímto tokenem + honeypotem + rate limitem, ne WordPress nonce.

### 6.3 Přístupnost a responzivita

- Mobile-first CSS, fungující od šířky 320 px; layout formuláře přepíná podle **šířky kontejneru** (container queries s fallbackem), ne jen podle šířky okna, aby fungoval ve sloupcích builderů.
- Dotykové cíle min. 44×44 px, velikost písma polí min. 16 px (zabrání zoomu v iOS), správné `inputmode`, `autocomplete` a `type` atributy (`email`, `tel`, `given-name`, `family-name`, `postal-code`, `street-address`).
- Plná ovladatelnost klávesnicí, viditelný focus, `aria-live` pro změny souhrnu a chyby, kontrast min. WCAG 2.1 AA, respektování `prefers-reduced-motion`.
- Bez `iframe`. Poznámka: brána Pays z bezpečnostních důvodů v iframe nefunguje, takže všude používáme přesměrování nebo bránou podporované inline řešení.

---

## 7. Platební brány: požadavky na jednotlivé adaptéry

U každé brány platí: použij **oficiální dokumentaci** (kap. 20), implementuj testovací i ostrý režim, ověření podpisu/pravosti notifikace, idempotenci, vrácení platby (pokud brána umožňuje) a zápis do logu (bez citlivých dat). Údaje níže jsou výsledkem rešerše z prosince 2026; **vše označené OVĚŘIT zkontroluj proti aktuální dokumentaci**.

### Matice podpory

| Brána | Jednorázově | Měsíční dary | Refund | Poznámka |
|---|---|---|---|---|
| Stripe | ano | ano (nativně, Subscriptions) | ano | Karty, Apple Pay, Google Pay |
| PayPal | ano | ano (Subscriptions API) | ano | CZK podporováno |
| Pays | ano | **režim „připomínka“** (veřejné API pro opakování není) | OVĚŘIT | API je neveřejné, aktivuje se na žádost |
| GoPay | ano | ano (`recurrence`) | ano | Inline i redirect |
| Comgate | ano | ano (po aktivaci u Comgate) | ano | Push notifikace + ověření přes `/status` |
| ThePay 2.0 | ano | OVĚŘIT | OVĚŘIT | REST API + SDK |
| GP webpay | ano | OVĚŘIT (dokumentace zmiňuje opakované platby) | OVĚŘIT | Podpis RSA |
| Fio banka (brána) | ano | OVĚŘIT | OVĚŘIT | Pravděpodobně GP webpay zprostředkovaná Fio bankou |
| ČSOB | ano | ano (`payment/recurrent`, OVĚŘIT detaily) | ano | eAPI 1.9, podpis RSA |
| Bankovní převod | ano | **trvalý příkaz** (párování každé platby) | ruční | QR platba, párování |

Pokud brána měsíční dary nepodporuje nebo je nemá správce aktivované, formulář u dané metody volbu „měsíčně“ **skryje** nebo nabídne režim „připomínka“ (kap. 8.3).

### 7.1 Stripe

- Autentizace: Secret key (doporučit **Restricted key** s minimálními právy) + Publishable key + **Webhook signing secret** (`whsec_…`), zvlášť pro test a live. Stripe Connect je mimo rozsah (volitelné později).
- Jednorázový dar: **Stripe Checkout Session** (`mode=payment`, `currency=czk`, `price_data` s dynamickou částkou, `client_reference_id` = `public_id` daru, `metadata` s `donation_id`, `campaign_id`). Výchozí je přesměrování na hostovaný Checkout (nejnižší PCI zátěž). Volitelně v pozdějším milníku Payment Element (embedded).
- Měsíční dar: Checkout Session `mode=subscription` s `price_data.recurring.interval=month` a dynamickou částkou (není třeba předem vytvářet Price objekty), `subscription_data.metadata`.
- Webhooky (ověření hlavičky `Stripe-Signature`, tolerance času, raw body): `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `checkout.session.expired`, `invoice.paid`, `invoice.payment_failed`, `customer.subscription.updated`, `customer.subscription.deleted`, `charge.refunded`. Pro předplatné je spouštěčem další platby `invoice.paid` (viz dokumentace Stripe Billing).
- Správa předplatného dárcem: odkaz do **Stripe Customer Portal** (volitelně) nebo vlastní zrušení přes API.
- Refund přes API z detailu daru. Minimální částky v CZK **OVĚŘIT** v dokumentaci Stripe a nastavit jako výchozí `min_amount` brány.
- Typy metod: karta, Apple Pay, Google Pay (automaticky v Checkoutu podle nastavení účtu).

### 7.2 PayPal

- REST API (OAuth2 client credentials), sandbox a live. Jednorázově: **Orders v2** (vytvoření objednávky v CZK, schválení dárcem, capture na serveru, nikdy z prohlížeče). Měsíčně: **Subscriptions API** (Catalog Product → Billing Plan → Subscription). Protože částka je volná, vytvářej plány **na požádání pro každou částku** a cachuj jejich ID (tabulka/volba `plan_id` podle částky a kampaně); případně použij přepsání ceny při vytvoření předplatného, pokud to API dovoluje (**OVĚŘIT**).
- Webhooky se **ověřují** voláním `verify-webhook-signature` (nebo ekvivalentem z aktuální dokumentace). Události: `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DENIED`, `PAYMENT.CAPTURE.REFUNDED`, `BILLING.SUBSCRIPTION.ACTIVATED`, `BILLING.SUBSCRIPTION.CANCELLED`, `BILLING.SUBSCRIPTION.SUSPENDED`, `BILLING.SUBSCRIPTION.PAYMENT.FAILED`, `PAYMENT.SALE.COMPLETED` (platba na předplatném), `PAYMENT.SALE.REFUNDED`, `PAYMENT.SALE.REVERSED`.
- Zobrazení: tlačítko „Zaplatit přes PayPal“ jako přesměrování (výchozí) nebo PayPal JS SDK tlačítko (volitelné později). Refund přes API.

### 7.3 Pays (pays.cz)

Zdroj: implementační manuál (PDF) a vývojářská stránka Pays.

- Zahájení platby: odkaz/tlačítko/GET nebo POST na `https://www.pays.cz/paymentorder` s parametry `Merchant`, `Shop`, `Currency` (`CZK`), `Amount` (**v haléřích**), `MerchantOrderNumber` (max 100 znaků, použij `public_id` nebo VS), `Email`, volitelně `Lang` (`CS-CZ`, `SK-SK`, `EN-US`, `DE-DE`) a `ReturnURL` (musí obsahovat doménu Shopu).
- Návrat dárce (success/error URL) je **pouze informativní**. Pravdu určuje **potvrzení na pozadí** (server-to-server, HTTPS **GET**) na naši URL s parametry `PaymentOrderID`, `MerchantOrderNumber`, `PaymentOrderStatusID`, `CurrencyID`, `Amount`, `CurrencyBaseUnits`, `PaymentOrderStatusDescription`, `hash`.
- Odpověď na notifikaci: HTTP **202** (případně 200), do 15 s. Jinak Pays opakuje po 3 minutách, max. 20×, poslední pokus po cca 8 hodinách. Stejné `PaymentOrderID` **nikdy nezpracuj dvakrát** (idempotence).
- Stavy `PaymentOrderStatusID`: `1` čeká na potvrzení offline platby, `2` nedokončeno, `3` úspěšně dokončeno (jen toto je zaplaceno).
- Podpis: `hash = HMAC-MD5(PaymentOrderID + MerchantOrderNumber + PaymentOrderStatusID + CurrencyID + Amount + CurrencyBaseUnits, API heslo)`. Heslo je „Heslo pro API“ v administraci obchodníka (Nastavení, Komunikační adresy). **OVĚŘIT:** manuál neuvádí oddělovače polí ani kódování výstupu (příklad má 32 hex znaků). Napiš ověření jako izolovanou funkci s unit testy proti příkladu z manuálu a při nesouladu založ otázku do `OPEN-QUESTIONS.md`.
- Částka: `Amount=34100` s `CurrencyBaseUnits=100` = 341 Kč. Vždy porovnej s částkou v DB.
- Testování: po registraci a aktivaci je k dispozici „Testovací platba“; testovací rozhraní a přístupy dostane vývojář e-mailem od Pays. Návratové adresy se musí po aktivaci nahlásit Pays. V nastavení pluginu zobraz přesné URL, které má správce Pays nahlásit (success, error, potvrzení na pozadí).
- **Opakované platby:** veřejné API pro opakování není popsáno (API je neveřejné a zpřístupňuje se na žádost, vytváří platební odkazy a předpisy). Pays má v administraci „platební předpisy“ a opakované požadavky, ale pro plugin použij **režim připomínka** (kap. 8.3). Adaptér připrav tak, aby šel později rozšířit, pokud správce získá přístup k API.
- Plugin nesmí Pays zobrazovat v iframe.

### 7.4 GoPay

- REST API s OAuth2 (client credentials). Token s rozsahem `payment-create` (vytváření a dotaz na stav) nebo `payment-all`; platnost tokenu 30 minut, cachuj ho v transientu. Prostředí: sandbox `https://gw.sandbox.gopay.com/api`, ostré `https://gate.gopay.cz/api`.
- Vytvoření platby: `POST /payments/payment` s tělem (částka v haléřích, `currency=CZK`, `order_number`, `order_description`, `payer` s e-mailem a jménem, `target` typu `ACCOUNT` s `goid`, `callback.return_url` a `callback.notification_url`, `lang`). Odpověď obsahuje `id` a `gw_url`. Režimy: přesměrování na `gw_url` nebo **inline** (JS `_gopay.checkout`) jako volitelný milník.
- Notifikace: HTTP GET na `notification_url` s query `id` (u následných plateb i `parent_id`). **Obsah notifikace nepovažuj za důvěryhodný:** po jejím příchodu vždy zavolej `GET /payments/payment/{id}` a rozhodni podle odpovědi.
- Měsíční dary: stejné volání s objektem `recurrence` (cyklus `MONTH`, perioda 1, datum ukončení `recurrence_date_to`; **OVĚŘIT** přesné názvy hodnot). Režim „automatická opakovaná platba“ (GoPay si strhává sám) preferuj; režim „na vyžádání“ (`ON_DEMAND`) jen jako alternativa, kde dalším platbám ovládáš termín i částku sám. Zrušení opakování: `POST /payments/payment/{id}/void-recurrence`.
- Refund: `POST /payments/payment/{id}/refund`. Opakované platby vyžadují u GoPay aktivaci; adaptér musí srozumitelně hlásit „brána nemá opakování povoleno“.

### 7.5 Comgate

- REST API (v2.0), údaje: `merchant` (ID e-shopu z klientského portálu), `secret`, testovací příznak `test`. Částky v haléřích.
- Vytvoření platby: `create` (min. `price`, `curr=CZK`, `label`, `refId` = naše `public_id`/VS, `email`, `method`, `prepareOnly`, `country`, `lang`), odpověď s `transId` a URL k přesměrování. Možnost „inline“ pro karty jako pozdější milník.
- **Push notifikace** (URL se nastavuje v klientském portálu; POST `x-www-form-urlencoded` nebo JSON). Podle dokumentace nemusí push přesně odrážet konečný stav, proto po každé notifikaci **zavolej `status`** pro `transId` a podle něj rozhodni. Při neúspěšném doručení Comgate opakuje (až 1000 pokusů), proto vracej rychle správný HTTP kód.
- Měsíční dary: první platba s `initRecurring=true`, další platby voláním `recurring` s `initRecurringId`. **Vyžaduje aktivaci opakovaných plateb u podpory Comgate.** Zrušení: příslušná metoda API (**OVĚŘIT** v dokumentaci: `cancel`).
- Refund: metoda `refund`. Podporuj také `preauth` jen pokud to dává smysl (u darů **ne**, nepoužívej).

### 7.6 ThePay 2.0

- REST API: produkce `https://api.thepay.cz/`, brána `https://gate.thepay.cz/`; demo `https://demo.api.thepay.cz/` a `https://demo.gate.thepay.cz/`. Přihlašovací údaje: `merchantId`, `projectId`, API heslo (**OVĚŘIT** autentizaci a podpisy v oficiální dokumentaci a v jejich PHP klientovi `thepay/api-client`, ten můžeš použít jako referenci, ne jako závislost).
- Platba se zakládá přes REST API, dárce se přesměruje na URL z odpovědi. Stavy dle analytické dokumentace ThePay: `waiting_for_payment`, `waiting_for_confirmation`, `paid`, `preauthorized` a další (**OVĚŘIT** úplný výčet). Přesměrování dárce nebereš jako důkaz zaplacení; spoléháš na **notifikaci** a na **aktivní dotaz** na stav platby.
- Metody dle Toret.cz: karty, Google Pay, Apple Pay, bankovní tlačítka CZ/SK, QR/online převody. U darů **nenabízej** PlatímPak ani Bitcoin, pokud správce výslovně nezapne.
- Měsíční dary a refundy: **OVĚŘIT**, zda a jak je ThePay REST API umožňuje. Pokud ne, použij režim „připomínka“.

### 7.7 GP webpay a Fio banka (brána)

- **GP webpay** používá HTTP API s přesměrováním dárce. Produkce `https://3dsecure.gpwebpay.com/pgw/order.do`, test `https://test.3dsecure.gpwebpay.com/pgw/order.do`.
- Požadavek: parametry `MERCHANTNUMBER`, `OPERATION=CREATE_ORDER`, `ORDERNUMBER` (číselné, unikátní, použij samostatný číselník v DB), `AMOUNT` (haléře), `CURRENCY=203` (CZK), `DEPOSITFLAG=1`, `MERORDERNUM`, `URL` (návratová adresa), `DESCRIPTION`, `MD`, `DIGEST` (podpis soukromým klíčem). Odpověď přichází přes prohlížeč s parametry včetně `PRCODE`, `SRCODE`, `RESULTTEXT`, `DIGEST`, `DIGEST1`; ověřují se **veřejným klíčem GPE**. `DIGEST1` se počítá stejně jako `DIGEST`, ale navíc se na konec řetězce přidá `MERCHANTNUMBER`. Přesné pořadí polí a algoritmus (RSA-SHA1/SHA256) **OVĚŘIT** v technické specifikaci z portálu GP webpay.
- Klíče: správce nahraje soukromý klíč (PEM) a heslo k němu, veřejný klíč GPE (test i produkce zvlášť). Soukromý klíč ukládej šifrovaně nebo mimo webroot (cesta v konstantě); nikdy ho nevypisuj.
- Protože HTTP API vrací výsledek jen přes prohlížeč, je nutná **aktivní kontrola stavů** čekajících plateb přes cron (WS API v2.0, SOAP, metoda zjištění stavu platby; **OVĚŘIT** dostupnost a název metody). Toret plugin řeší totéž cronem.
- **Fio banka (brána):** podle uživatelského manuálu ECOMM Fio banky jde o platební bránu **GP webpay zprostředkovanou Fio bankou**. Implementuj ji jako **profil** adaptéru GP webpay (jiné přednastavení názvu a odkazů, stejný kód), po ověření (**OVĚŘIT**, že se liší jen údaji a klíči). Fio API pro párování bankovních převodů je samostatná věc (kap. 7.10).
- Opakované platby a „platba jedním kliknutím“ existují v dokumentaci GP webpay (uložená karta, předplatné). Zda je lze využít pro měsíční dary, **OVĚŘIT** a případně použij režim „připomínka“.

### 7.8 ČSOB platební brána

- eAPI **1.9** (dokumentace: GitHub wiki `csob/paymentgateway`). Prostředí test a produkce se liší URL i veřejným klíčem banky. Produkční základ: `https://api.platebnibrana.csob.cz/api/v1.9/`; testovací adresu **OVĚŘIT** ve wiki.
- Podpis: požadavky podepisuj **soukromým klíčem obchodníka** (RSA, SHA-256 u verze 1.8+), odpovědi ověřuj **veřejným klíčem banky** (pozor na záměnu klíčů, což je nejčastější chyba integrací). Formát řetězce pro podpis a pořadí polí vyplývá z wiki, **neodhaduj ho**, napiš unit testy s příkladovými daty z dokumentace.
- Průběh: `payment/init` (částky v setinách měny, `merchantId`, `orderNo`, `dttm`, `returnUrl`, `cart`, …) → přesměrování na `payment/process` → návrat dárce s podepsanými parametry (`payId`, `resultCode`, `paymentStatus`, `signature`, …) → ověření podpisu a **potvrzení stavu voláním `payment/status`**. Podle wiki je platba úspěšná ve stavu „čeká na zúčtování“ (**OVĚŘIT** kódy stavů).
- Doplňkové operace: `payment/reverse`, `payment/refund`, `payment/close`, `echo`. Měsíční dary: `payment/recurrent` (registrace + následné provedení), případně OneClick; **OVĚŘIT** podmínky v eAPI 1.9. Podobně jako u GP webpay může být nutná cron kontrola stavů.
- Test: ČSOB vyžaduje projít testovacím procesem před vydáním ostrých údajů. Plugin musí mít plnohodnotný testovací režim.
- Další metody ČSOB (ČSOB tlačítko, Google Pay, Apple Pay) zapínej jako volitelné po prvním funkčním průchodu kartou.

### 7.9 Společný „čekající platby“ cron

- Každých 5 až 15 minut (nastavitelné) projdi dary ve stavu `pending` starší než 5 minut a mladší než 48 hodin u bran, kde je to potřeba (GP webpay/Fio, ČSOB, případně ostatní jako pojistka při výpadku webhooku), a zavolej `fetch_status()`.
- Po nastavené době (výchozí 24 h) převeď neukončené dary na `abandoned` (bez e-mailu dárci, volitelně připomínka v hodnotě „dokončete dar“, výchozí vypnuto).
- Pro cron použij WP-Cron s možností pozorovat zpoždění (varování v „Stavu systému“, když cron neběží) a doporučení systémového cronu. Pokud je nainstalován Action Scheduler, můžeš ho využít, ale nesmí být povinný.

### 7.10 Bankovní převod, QR platba a automatické párování

**Ruční převod (offline dar):**

- Po zvolení metody „Bankovní převod“ se dar vytvoří ve stavu `awaiting_transfer` s unikátním **variabilním symbolem** (10 číslic, bez kolizí). Zobrazí se (a pošle e-mailem) číslo účtu, IBAN, VS, zpráva pro příjemce, částka a **QR platba** ve formátu **SPAYD** (`SPD*1.0*ACC:{IBAN}*AM:{částka}*CC:CZK*X-VS:{VS}*MSG:{zpráva}`, bez diakritiky a v mezích délky). Implementuj převod čísla účtu (předčíslí-číslo/kód banky) na IBAN a validaci (modulo 11 u čísla účtu, modulo 97 u IBAN).
- QR kód generuj lokálně (SVG), bez externích služeb.
- Správce může dar ručně označit jako zaplacený. Neodeslané převody po lhůtě (výchozí 14 dní) přejdou na `abandoned`, volitelně po připomínce.

**Měsíční dary převodem (trvalý příkaz):** dárce dostane instrukce k nastavení trvalého příkazu se **stálým VS** předplatného. Každý příchozí převod se spáruje a vytvoří dar typu `recurring_renewal`. Chybějící platbu plugin rozpozná jako zpožděnou (kap. 8.4).

**Automatické párování z bankovních výpisů:**

- Rozhraní `BankProviderInterface` (stáhnout nové pohyby → vrátit normalizované transakce). První implementace: **Fio banka přes API bankovnictví** (read-only token generovaný v internetovém bankovnictví, 64 znaků; po vytvoření tokenu se aktivuje s malým zpožděním; API povoluje **max. 1 požadavek za 30 sekund na token**, proto respektuj limit a řeš chybu HTTP 409; používej stahování „od posledního stažení“ s uloženým kurzorem; **OVĚŘIT** aktuální URL API, protože Fio v roce 2024 adresu měnil, a formát JSON). Token se šifruje, a plugin upozorní správce před vypršením platnosti tokenu.
- Druhá implementace: **import CSV/ABO/GPC/camt.053 souboru** ručním nahráním (pro ostatní banky), s mapováním sloupců. Další banky jako pozdější rozšíření.
- Párovač (`Matcher`): primárně podle **VS** + shoda částky; výsledek `matched` (označí dar jako zaplacený a spustí běžný tok), `amount_mismatch` (VS souhlasí, částka ne: upozornění správci, možnost uznat), `unmatched` (nespárováno: správce může ručně přiřadit k daru nebo vytvořit nový dar), `duplicate`. Stejná banková transakce se nikdy nezpracuje dvakrát (`external_id`).
- Plánování: cron (výchozí 15 minut) + tlačítko „Stáhnout teď“. Nástěnka zobrazuje barevně: spárováno (zelená), nesoulad částky (oranžová), nespárováno (bílá/šedá).
- Neporovnávej jména dárců jako důkaz, jen VS a částku.

---

## 8. Opakované (měsíční) dary

### 8.1 Obecně

- Pouze interval měsíc. Dárce volí částku a **den v měsíci jen u režimů, kde to brána dovoluje**; jinak platí den první platby. Ošetři měsíce bez 29.–31. dne (poslední den měsíce).
- Volitelné omezení: neomezeně, nebo po N platbách / do data. Nastavitelné na kampani.
- Stavy předplatného: `pending` (čeká na první platbu) → `active` → `past_due` (nezdařená platba) → `cancelled` / `expired` / `completed`.
- Každá následná platba vytvoří samostatný záznam v `dcz_donations` (`recurring_renewal`) s vazbou na předplatné, takže reporty a potvrzení fungují jednotně.

### 8.2 Režimy obnovy (`mode_of_renewal`)

| Režim | Kdo strhává | Brány |
|---|---|---|
| `gateway_native` | brána sama (Stripe Billing, PayPal Subscriptions, GoPay automatická opakovaná platba) | Stripe, PayPal, GoPay |
| `gateway_merchant_initiated` | náš plugin v termínu zavolá API brány s uloženým tokenem/ID | Comgate, ČSOB, případně GP webpay/ThePay po ověření |
| `reminder` | dárce platí každý měsíc ručně z odkazu | Pays, a kdekoli, kde opakování není dostupné |
| `bank_standing_order` | dárce má trvalý příkaz, plugin páruje | bankovní převod |

### 8.3 Režim „připomínka“ (fallback)

Pro brány bez opakování: plugin si předplatné eviduje sám a každý měsíc v nastavený den (výchozí 3 dny před termínem, nastavitelné) pošle dárci e-mail s **jedinečným odkazem na zaplacení** konkrétní měsíční platby (vytvoří nový dar `pending` a odkaz na jeho platbu přes zvolenou bránu). Po zaplacení se předplatné posune. Po N nezaplacených termínech (výchozí 2) se předplatné automaticky ukončí s informačním e-mailem. Dárci i správci musí být jasně sděleno, že jde o platbu s ruční potvrzením (v textech formuláře).

### 8.4 Neúspěšné platby (dunning)

- Při `invoice.payment_failed` (Stripe), `PAYMENT.FAILED` (PayPal) a obdobných událostech: stav `past_due`, e-mail dárci s odkazem na aktualizaci platební metody (kde brána umožňuje; jinak na nový odkaz k zaplacení), e-mail správci.
- Počet pokusů a lhůty podle brány; plugin nesmí pokusy zdvojovat tam, kde je řeší brána. Po vyčerpání pokusů → `cancelled` s důvodem.
- Přehled „rizikových“ předplatných na dashboardu.

### 8.5 Správa dárcem

- Přes **dárcovský portál** (kap. 9) nebo tokenizovaný odkaz v e-mailu: zrušení, změna částky (kde to brána umí; jinak zrušit a založit nové), aktualizace údajů, stažení potvrzení.
- Zrušení volá `cancel_subscription()` brány a zapíše se do auditu.

---

## 9. Dárcovský portál a účty dárců

- Shortcode `[donate_portal]`. Přihlášení **odkazem zaslaným e-mailem** (magic link, jednorázový token s expirací, ukládat jen hash), bez nutnosti WP účtu. Rate limit na vyžádání odkazu, odpověď vždy neutrální (nevyzrazuj, zda e-mail existuje).
- Obsah: historie darů, aktivní předplatná (zrušení, změna částky), potvrzení ke stažení (PDF), úprava osobních údajů, odhlášení.
- Volitelně automatické vytvoření WP uživatele s rolí `dcz_donor` (výchozí vypnuto). Jinak dárce zůstává mimo `wp_users`.
- Integrace s nástroji soukromí WordPressu: export a výmaz osobních údajů (`wp_privacy_personal_data_exporters` / `…_erasers`). Výmaz = **anonymizace** (dary a částky zůstanou pro účetnictví, osobní údaje se odstraní), s výjimkami podle zákonných lhůt (potvrzení o daru uchovat).

---

## 10. Potvrzení o daru (pro odpočet z daní)

> Právní upozornění pro vývoj: plugin nemá nahrazovat daňové poradenství. Texty a náležitosti musí jít upravit v nastavení a správce je odpovědný za jejich správnost.

- **Obsah potvrzení** (minimum podle běžné praxe k § 15 ZDP): příjemce daru (název, sídlo, IČO), dárce (jméno/firma, adresa, případně datum narození nebo IČO), **hodnota daru**, **předmět daru** (peněžitý dar), **účel**, na který byl dar poskytnut, **datum poskytnutí**. Volitelně číslo potvrzení, místo a datum vystavení, razítko/podpis (obrázek z nastavení).
- Typy: **jednotlivé** potvrzení (po zaplacení daru, pokud ho dárce požadoval) a **roční souhrnné** (hromadné generování v lednu za předchozí rok pro všechny dárce, kteří o něj stojí nebo mají zapnuté trvalé zasílání).
- Číslování: konfigurovatelná řada (např. `DAR-{YYYY}-{NNNN}`), bez mezer, bez duplicit, transakčně bezpečné.
- PDF: generované lokálně, česká diakritika, uložené mimo veřejně dostupnou cestu (např. `wp-content/uploads/donate-cz/private/` s `.htaccess`/`index.php` ochranou a stahování přes autorizovaný endpoint s tokenem). Odeslání e-mailem jako příloha a stažení v portálu.
- Storno/oprava: vystavení opravného potvrzení, původní označit jako stornované (`voided_at`), nikdy nemazat.
- Informační text pro dárce ve formuláři (editovatelný, **nezadrátovat v kódu**): podmínky odpočtu se mění. Podle dostupných informací z prosince 2026 platí pro fyzické osoby minimální úhrnná hodnota darů za rok 1 000 Kč (nebo více než 2 % základu daně) a zvýšený strop až 30 % základu daně pro zdaňovací období 2024 až 2026, po tomto období se může vrátit původní 15 %. Proto tyto hodnoty ukládej jako **textové volby**, ne jako konstanty. Odpočet může uplatnit jen dar poskytnutý **oprávněnému příjemci** a na zákonem vymezený účel; v nastavení je přepínač „Příjemce je oprávněn k odpočtu“ a plugin bez něj potvrzení nenabízí.
- Údaje potřebné pro potvrzení se od dárce sbírají **jen když o potvrzení požádá** (minimalizace dat).

---

## 11. Reporty a analytika

- Období (dnes, týden, měsíc, rok, vlastní), srovnání s předchozím obdobím.
- Přehledy: příjmy v čase (graf), počet darů, průměrný dar, mediánový dar, jednorázové vs. opakované příjmy, **MRR** a odchod předplatných (churn), příjmy podle kampaně, brány, metody, formuláře/stránky (zdrojová stránka a UTM), noví vs. vracející se dárci, top dárci, doživotní hodnota dárce, míra dokončení formuláře (zahájeno vs. zaplaceno), neúspěšné platby podle příčiny.
- Export každého reportu do CSV. Výpočty z agregačních dotazů s indexy; u velkých objemů cache do transientů s invalidací při změně stavu daru.
- Dashboard widget do WP nástěnky (volitelný).

---

## 12. Shortcody, bloky a kompatibilita s page buildery

### 12.1 Shortcody

Všechny shortcody mají prefix `donate_`, vrací HTML (nikdy `echo`), každý atribut je validován a escapován. Atributy je možné dosadit i dynamickými daty buildru.

| Shortcode | Účel | Hlavní atributy |
|---|---|---|
| `[donate_form id="12"]` | Dárcovský formulář kampaně | `id` (kampaň), `layout` (`stepper`/`single`), `amounts` (např. `200,500,1000`), `default_amount`, `frequency` (`once`/`monthly`/`both`/`monthly_default`), `methods` (omezení metod), `show_goal`, `show_title`, `show_description`, `theme` (id předvolby vzhledu), `button_text`, `class`, `redirect` |
| `[donate_button id="12" text="Darovat"]` | Tlačítko otevírající formulář v **modálním okně** | `id`, `text`, `style`, `amount`, `frequency`, `class` |
| `[donate_progress id="12"]` | Ukazatel plnění cíle | `show` (`amount,percent,donors,days_left`), `style` (`bar`/`circle`), `live` (obnovit přes REST) |
| `[donate_campaign id="12"]` | Karta kampaně (obrázek, popis, ukazatel, tlačítko) | `layout`, `show_form` (`inline`/`modal`/`link`) |
| `[donate_campaigns]` | Mřížka/seznam kampaní | `type`, `status`, `limit`, `columns`, `order` |
| `[donate_donors id="12"]` | Poděkování/seznam posledních dárců (respektuje anonymitu a souhlas se zveřejněním) | `limit`, `show_amount`, `show_date`, `style` |
| `[donate_stats id="12" show="total"]` | Jednotlivé číslo (vybráno, počet dárců, cíl, %, zbývá dní) pro vlastní layouty | `show`, `format` |
| `[donate_share id="12"]` | Sdílení kampaně (odkaz, kopírovat, Web Share API, sociální sítě bez trackerů) | `networks` |
| `[donate_portal]` | Dárcovský portál (kap. 9) | `show` (`donations,subscriptions,receipts,profile`) |
| `[donate_thankyou]` | Obsah stránky poděkování (stav daru, shrnutí, údaje k převodu s QR) | `show_receipt_link` |

U `[donate_form]` bez `id` použij výchozí kampaň z nastavení. Na stránku lze umístit více formulářů; každý instance je izolovaná (unikátní `id` prvků, žádné kolize).

### 12.2 Gutenberg blok

Tenký **dynamický blok** „Donate CZ: formulář“ (a stejně pro progress/button), který jen volá stejný PHP renderer jako shortcode. Žádná duplicitní logika.

### 12.3 Page buildery (Divi, Bricks, Elementor, WPBakery, Beaver Builder…)

Požadavky na chování, které zajistí, že shortcode „prostě funguje“ všude:

1. **Žádná závislost na `the_content` ani na šablonách tématu.** Renderer musí fungovat při zavolání z libovolného kontextu (Divi Code/Text modul, Elementor Shortcode widget, Bricks Shortcode/Code element, Gutenberg Shortcode blok, widget v sidebaru, ACF pole, `do_shortcode()` v PHP).
2. **Načítání assetů:** v callbacku shortcodu zavolej `wp_enqueue_style/script` (styly a skripty se registrují vždy, jen se řádkově zařadí při použití). Pokud builder tiskne obsah po hlavičce, zajisti, aby CSS a JS dorazily i tak (zařazení před `wp_footer`; jako pojistku vlož kritické CSS inline u prvního výskytu). V nastavení přepínač **„Načítat skripty a styly na všech stránkách“** (pro buildery s AJAX načítáním obsahu, popupy a tabulkami).
3. **Dynamické/AJAXové načtení obsahu** (Elementor Popup, Divi overlay, Bricks popup, záložky/akordeony, infinite load, náhled ve vizuálním editoru): inicializace JS přes **delegované události a `MutationObserver`**, plus veřejná událost `dcz:init` a funkce `window.DonateCZ.init(rootElement)` pro ruční inicializaci. Žádný `DOMContentLoaded`-only inicializátor.
4. **Izolace stylů:** všechny třídy s prefixem `dcz-`, kořenový element `.dcz-root` s reset-lite pravidly jen uvnitř sebe; vzhled řízený **CSS proměnnými** (`--dcz-color-primary`, `--dcz-radius`, `--dcz-font-family: inherit`, …), aby styly tématu a builderu pluginu nerozbily a naopak. Nepoužívej `!important` kromě zdůvodněných výjimek. Písmo výchozí `inherit`.
5. **Editor náhled:** v editorech builderů (Elementor/Divi/Bricks vizuální režim) vykresluj formulář v „bezpečném“ náhledovém režimu bez volání platebních bran a bez odesílání dat (detekce přes konstanty/hooky builderů nebo parametr).
6. **Bezpečné zpracování shortcodů v textových polích buildrů** (editory často nahrazují rovné uvozovky typografickými): atributy parsuj tolerantně (`“` `”` → `"`) a otestuj vkládání shortcodu v Divi 4, Divi 5, Bricks i Elementoru.
7. **Volitelné nativní prvky** (pozdější milník, vždy jen tenký obal nad stejným rendererem): Elementor widget, Bricks element, Divi modul. Do té doby je shortcode plnohodnotná cesta.
8. Funguje v **modálním okně** (`[donate_button]`) s focus trapem, zavíráním Esc a návratem fokusu, scroll lock bez poskakování stránky na iOS.

### 12.4 Cache a výkon na frontendu

- Skripty a styly minifikované, `defer`, verze pro cache busting, celková váha frontendu (JS+CSS) cíl **< 60 kB gzip** bez grafů.
- Progress ukazatele: server vykreslí aktuální hodnotu; volitelný atribut `live="true"` ji obnoví přes REST (`GET /wp-json/donate-cz/v1/campaigns/{id}/progress`, krátká cache).
- Žádné databázové dotazy na frontendu navíc, než je nutné (cache výsledků kampaně v object cache/transientu, invalidace při změně).

### 12.5 Šablony

Šablony ve složce `templates/` přepisovatelné v tématu (`{theme}/donate-cz/…`) s filtry. Každý výstup má filtr (`dcz_template_*`) a akce před/po.

---

## 13. Nastavení (admin) a vzhled

### 13.1 Záložky nastavení

1. **Obecné:** výchozí kampaň, režim (test/live), údaje o příjemci/organizaci (název, IČO, adresa, logo, podpis/razítko), kontaktní e-mail, stránky (poděkování, selhání, portál, podmínky, zásady ochrany osobních údajů), časy expirace (abandoned, převody), jazyk výchozích textů.
2. **Platby:** seznam bran se zapnutím, nastavením údajů (test/live), webhook URL, stavem připojení (**tlačítko „Otestovat připojení“**), směrování metod (kap. 4), poplatky a pokrytí poplatků, limity částek.
3. **Bankovní převod a párování:** číslo účtu, IBAN, banka, pole pro token Fio, interval stahování, šablona zprávy pro příjemce, délka VS, lhůty.
4. **Formulář:** výchozí layout, kroky, povinná/volitelná pole, texty a popisky, předvolené částky, souhlasy, anonymní dar, věnování, zpráva, antispam (honeypot, rate limit, Turnstile/hCaptcha/reCAPTCHA).
5. **Vzhled:** viz 13.2.
6. **E-maily:** viz kap. 14.3.
7. **Potvrzení:** řada číslování, šablona PDF (logo, hlavička, patička, texty), režim automatického zasílání, informační texty o odpočtu.
8. **Soukromí a data:** retence dat, anonymizace po N letech, texty souhlasů, verze souhlasu, nastavení logu, co udělat při odinstalaci (zachovat/smazat data, **výchozí zachovat**).
9. **Pokročilé:** načítat assety všude, vlastní CSS, vlastní JS události, REST přístup, ladicí režim, export/import nastavení.

### 13.2 Administrace vzhledu

- **Předvolby vzhledu** (Theme presets): správce může vytvořit více pojmenovaných předvoleb (např. „Světlý“, „Tmavý“, „Kompaktní“) a v shortcodu je volat `theme="id"`.
- Nastavitelné: primární a sekundární barva, barvy textu, pozadí, okrajů, chyb a úspěchu, zaoblení, stíny, velikost písma, řez písma (výchozí `inherit` z tématu), styl tlačítek (plné/obrysové/velikost), vzhled předvolených částek (dlaždice/pilulky/seznam), vzhled kroků (číslované/proužek/bez), vzhled ukazatele (lišta/kruh, barvy, výška, animace), šířka formuláře, odsazení, varianta karty kampaně.
- **Živý náhled** v administraci (vykreslení skutečného formuláře s vybranými nastaveními, na mobilní/tabletové/desktopové šířce).
- Výstup: CSS proměnné + malý kompilovaný CSS soubor/inline blok; nastavení nikdy nevyžaduje přegenerování velkého CSS.
- **Vlastní CSS** pole s varováním.
- Tmavý režim: respektuj `prefers-color-scheme` volitelně (přepínač), nebo jen přes CSS třídu rodiče.

---

## 14. Bezpečnost, e-maily, soukromí

### 14.1 Role a oprávnění

- Vlastní capabilities (`dcz_manage_campaigns`, `dcz_view_donations`, `dcz_manage_donations`, `dcz_refund`, `dcz_manage_donors`, `dcz_manage_settings`, `dcz_export`, `dcz_view_reports`), přiřazené `administrator` a nové roli `dcz_manager` (správce dárců bez přístupu k nastavení bran). Každá administrátorská akce kontroluje capability **a** nonce. Citlivé akce (refund, export, přístup k PDF) zapisuj do audit logu.

### 14.2 Bezpečnostní zásady

- Escapování výstupu (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`), sanitizace vstupu, `$wpdb->prepare`, žádný `eval`, žádné `extract`.
- Tajemství šifrovat při uložení (libsodium `sodium_crypto_secretbox` s klíčem odvozeným ze `wp_salt()`, nebo OpenSSL AES-256-GCM); v adminu zobrazovat maskovaně, při uložení prázdné hodnoty nic nepřepisovat. Konstanty z `wp-config.php` mají přednost.
- Webhook endpointy: bez WP autentizace, ale **vždy s ověřením pravosti** dané brány; omezení velikosti těla; rychlé odpovědi; chyby do logu, ne navenek.
- Veřejné REST endpointy s `permission_callback` a rate limitem; žádné vystavování interních ID.
- PCI: karetní údaje se nikdy nedotknou serveru (hostované stránky bran / jejich JS prvky). Cíl SAQ A.
- Soubory s potvrzeními mimo veřejnou cestu, stahování přes tokenizovaný endpoint s kontrolou vlastníka.
- Cílem je projít kontrolou **Plugin Check** a mít čistý `phpcs` WordPress-Extra + `phpstan` level 6.
- Toto je jen základ. **Úplný a závazný seznam opatření proti zneužití je v kap. 23** (card testing, podvržené webhooky, IDOR, zneužití přihlašovacích odkazů, formula injection, SSRF, dodavatelský řetězec, audit a hlášení zranitelností).

### 14.3 E-maily

- Odesílání přes `wp_mail()` (kompatibilní s SMTP pluginy). Nastavení odesílatele (jméno, e-mail, reply-to), HTML + textová alternativa, responzivní šablona se správou loga, barev, patičky.
- Šablony upravitelné v adminu s **chytrými značkami** (smart tags): `{donor_first_name}`, `{donor_last_name}`, `{donor_full_name}`, `{donor_salutation}`, `{amount}`, `{campaign_title}`, `{donation_date}`, `{donation_id}`, `{payment_method}`, `{variable_symbol}`, `{bank_account}`, `{iban}`, `{manage_link}`, `{receipt_link}`, `{site_name}`, `{organization_name}`, `{next_payment_date}`. **Oslovení:** nezkoušej automaticky skloňovat jména do 5. pádu. Výchozí `{donor_salutation}` = „Dobrý den,“ (případně s celým jménem po nastavení), správce může zvolit variantu.
- Sada e-mailů (dárci): potvrzení o přijetí daru, údaje k bankovnímu převodu (s QR), připomínka nezaplaceného převodu, potvrzení o založení měsíčního daru, potvrzení o obnovení, neúspěšná platba, připomínka platby (režim připomínka), zrušení předplatného, potvrzení o daru (PDF), přihlašovací odkaz do portálu, vrácení platby. Správci: nový dar, neúspěšná platba, nespárovaná/nesoulad převodu, nové/zrušené předplatné, chyba webhooku, expirace tokenu banky.
- Tlačítko **testovací odeslání**, náhled, deaktivace jednotlivých e-mailů, fronta s opakováním při selhání odeslání, log odeslání.
- Zákonem požadované: odkaz pro odhlášení u marketingových zpráv; transakční zprávy bez marketingu.

### 14.4 Soukromí (GDPR)

- Minimalizace sběru dat (adresa/datum narození jen při žádosti o potvrzení).
- Záznam souhlasu (čas, verze znění, IP hash).
- Retence a anonymizace (nastavitelná), export a výmaz přes nástroje WP (kap. 9), IP adresy ukládej jen jako hash se solí.
- Návrh textu pro stránku zásad ochrany osobních údajů přes `wp_add_privacy_policy_content()` (včetně seznamu zpracovatelů: použité platební brány).

---

## 15. Kvalita kódu a testování

- Standard: WordPress Coding Standards (`phpcs`, ruleset WordPress-Extra + vlastní výjimky zdokumentované), `phpstan` level 6 (rozšíření pro WP), typované vlastnosti a návratové typy, `declare(strict_types=1)`.
- **Unit testy** (PHPUnit, bez WP, kde to jde): `Money`, stavový automat daru/předplatného, `Spayd`, převod čísla účtu na IBAN, validace modulo, generování VS, **ověřování podpisů všech bran** (s fixturami z dokumentace: Pays hash, GP webpay DIGEST/DIGEST1, ČSOB RSA-SHA256, Stripe signature, Comgate/GoPay ověření přes status, PayPal), párovač bankovních pohybů, šifrování tajemství.
- **Integrační testy** (WP test suite / `wp-env`): vytvoření daru přes REST, zpracování webhooku (včetně duplicitního doručení a podvržené částky), přechody stavů, generování potvrzení a číslování bez duplicit, migrace DB.
- **E2E** (Playwright proti `wp-env`): průchod formulářem na mobilní i desktopové šířce, vložení shortcodu do stránky ve výchozím editoru; test s mock bránou (vlastní `MockGateway` pro vývoj a testy, aktivní jen v debug režimu).
- **Kontrola builderů:** manuální kontrolní seznam (kap. 19, milník 9) pro Divi, Bricks, Elementor.
- Dokumentace: `README`, `docs/GATEWAYS.md` (postup nastavení každé brány v češtině, včetně toho, co poslat podpoře dané brány: např. URL notifikací), `docs/HOOKS.md`.

---

## 16. Lokalizace

- Text domain `donate-cz`, zdrojové řetězce anglicky, kompletní **`cs_CZ`** překlad (`.po/.mo` + JSON pro JS). Slovenský překlad volitelně.
- Formát částek: `1 000 Kč` (pevná mezera, `Kč` za číslem), data `d. m. Y`, desetinná čárka. Nikdy nespoléhej na `number_format` bez locale; vlastní formátovač `Money::format()`.
- Správné množné číslo v češtině (1 dar, 2 dary, 5 darů) přes `_n()` s ohledem na tři české tvary (použij `_n()` s plurálními formami z `.po`).
- Kompatibilita s **Polylang** a **WPML**: překlad textů formuláře a e-mailů (registrace řetězců `pll_register_string` / `wpml_register_single_string`), kampaně jako CPT překladatelné, jazyk dárce uložit k daru (`locale`) a e-maily posílat v něm.
- Předat bráně jazyk platební stránky (Pays `Lang`, GoPay `lang`, Comgate `lang`, atd.).

---

## 17. Hooky a REST API (pro rozšiřitelnost)

- REST namespace `donate-cz/v1`: `session`, `donations` (POST, vytvoření daru), `campaigns/{id}/progress`, `webhook/{gateway}`, `portal/*` (autorizované tokenem), `bank/sync` (jen správce).
- Akce: `dcz_donation_created`, `dcz_donation_status_changed`, `dcz_donation_paid`, `dcz_donation_refunded`, `dcz_subscription_created`, `dcz_subscription_status_changed`, `dcz_subscription_renewed`, `dcz_receipt_issued`, `dcz_bank_transaction_matched`, `dcz_before_form`, `dcz_after_form`.
- Filtry: `dcz_gateways`, `dcz_payment_methods`, `dcz_form_fields`, `dcz_form_args`, `dcz_amount_validation`, `dcz_email_content`, `dcz_smart_tags`, `dcz_receipt_data`, `dcz_template_*`, `dcz_shortcode_atts_*`.
- Dokumentuj je v `docs/HOOKS.md`.

---

## 18. Instalace, aktualizace, odinstalace

- Aktivace: kontrola požadavků, vytvoření tabulek, rolí, výchozích voleb, volitelně vytvoření stránek (poděkování, portál) s vloženými shortcody.
- Aktualizace: verzované migrace, žádná ztráta dat, test migrace z předchozí verze.
- Deaktivace: odstranění naplánovaných úloh.
- Odinstalace (`uninstall.php`): **výchozí zachová data** (dary jsou účetní záznamy). Smazání všech dat jen při explicitně zapnuté volbě („Smazat všechna data při odinstalaci“) s varováním.
- Multisite: plugin musí běžet na jednotlivé stránce, síťová aktivace nesmí selhat (každý blog vlastní tabulky).

---

## 19. Milníky a akceptační kritéria

Každý milník = samostatný commit/tag, funkční, s testy.

**M0: Repozitář, verzování a CI.** `git init`, struktura repozitáře a soubory z kap. 22.2, hlavička pluginu, `bin/check-version.php` a `bin/bump-version.php`, `CHANGELOG.md`, `SECURITY.md`, `docs/GITHUB-SETUP.md`, workflow `ci.yml`, `security.yml`, `release.yml` (zatím s prázdným pluginem), pre-commit kontrola tajemství, `.distignore` a testovací sestavení ZIPu. *Akceptace:* `check-version` hlásí shodu a při rozdílu selže, ZIP se sestaví bez dev souborů a jde nainstalovat a aktivovat v čistém WordPressu, workflow jsou syntakticky platná (`actionlint`), akce jsou připnuté na SHA, nic se nepushuje bez pokynu.

**M1: Jádro a infrastruktura.** Struktura pluginu, autoloader, aktivace/migrace, tabulky, `Money`, nastavení (šifrování), logger, capabilities, základ adminu, `MockGateway`. *Akceptace:* aktivace bez chyb, tabulky vytvořeny, unit testy `Money` a stavových automatů zelené, `phpcs`/`phpstan` čisté.

**M2: Kampaně a formulář.** CPT kampaně, admin editor, shortcody `[donate_form]`, `[donate_progress]`, `[donate_button]` (modal), REST vytvoření daru, session token, antispam, vícekrokový formulář, responzivní CSS s proměnnými, přístupnost. Platba přes `MockGateway`. *Akceptace:* formulář funguje na šířce 320 px až desktop, bez konzolových chyb, projde klávesnicí, funguje ve výchozím editoru a v modálu, po stránce s cache funguje (bez nonce v HTML).

**M3: Stripe + zpracování plateb.** Adaptér Stripe (jednorázově), webhook, `PaymentProcessor` s idempotencí, e-maily (potvrzení), seznam darů v adminu, refund. *Akceptace:* testovací platba karty projde end-to-end, duplicitní webhook nezdvojí dar, podvržená částka je odmítnuta, refund funguje.

**M4: Měsíční dary (Stripe, PayPal, GoPay) a portál.** Subscriptions v DB, Stripe Billing, PayPal adaptér (Orders + Subscriptions), GoPay adaptér (včetně opakování), dunning e-maily, dárcovský portál s magic linkem, zrušení předplatného. *Akceptace:* měsíční dar se založí, obnoví (simulovaný webhook) a zruší; stavy správné.

**M5: České brány.** Pays, Comgate, ThePay 2.0, GP webpay (+ profil Fio), ČSOB, cron kontrola čekajících plateb, režim „připomínka“ pro brány bez opakování, měsíční dary u bran, kde to dokumentace dovoluje. *Akceptace:* pro každou bránu jsou unit testy podpisů s fixturami z dokumentace, webhook/návrat/dotaz na stav fungují proti sandboxu/mocku, `docs/GATEWAYS.md` hotové, `OPEN-QUESTIONS.md` obsahuje všechna nevyřešená **OVĚŘIT**.

**M6: Bankovní převod, QR, párování.** SPAYD + IBAN, převodní dar, Fio API párování, import CSV, nástěnka nespárovaných, trvalé příkazy pro měsíční dary. *Akceptace:* převod s VS se automaticky spáruje, nesoulad částky se zobrazí, duplicitní pohyb se nezpracuje dvakrát, respektován limit 1 požadavek/30 s.

**M7: Potvrzení o daru.** Číslování, PDF, jednotlivá i roční potvrzení, zasílání, portál, storno/oprava. *Akceptace:* PDF s českou diakritikou, číslování bez mezer a duplicit i při souběhu, soubory nedostupné bez tokenu.

**M8: Reporty, dárci, ostatní shortcody.** Dashboard, reporty, správa dárců (sloučení, anonymizace), exporty CSV, `[donate_campaign]`, `[donate_campaigns]`, `[donate_donors]`, `[donate_stats]`, `[donate_share]`, `[donate_thankyou]`, Gutenberg bloky, předvolby vzhledu a živý náhled, GDPR nástroje. *Akceptace:* reporty sedí s ručním součtem testovacích dat, exporty se v Excelu otevřou správně (UTF-8 BOM, `;`).

**M9: Page buildery, lokalizace, finalizace.** Ruční kontrola v **Divi (4 i 5), Bricks, Elementor** (Shortcode/Code moduly, popupy, vizuální editor), Polylang/WPML, kompletní `cs_CZ`, výkon (váha assetů), Plugin Check, dokumentace, `readme.txt`. Volitelně: nativní widgety Elementor/Bricks/Divi, inline GoPay/Comgate/Payment Element, ARES doplnění podle IČO.
*Kontrolní seznam builderů:* formulář se vykreslí a odešle; vícekrokový průvodce funguje; modální okno z popupu builderu funguje; styly se vzájemně nerozbijí; náhled v editoru nevolá brány; na mobilu bez horizontálního posunu; dva formuláře na jedné stránce nekolidují.

**M10: Aktualizace z GitHubu, zabezpečení a vydání 1.0.** Updater z GitHub Releases s ověřením SHA-256 a podpisu Ed25519 (kap. 22.3, 22.4), bezpečný režim při selhání migrace s frontou webhooků, kompletní ochrana proti card testingu včetně nouzového vypínače (23.2), audit log a upozornění správci (23.10), bezpečnostní testy ke každé hrozbě z tabulky 23.1, `docs/SECURITY-CHECKLIST.md`, `docs/UPGRADE.md`, ostré vydání `1.0.0` přes `release.yml`. *Akceptace:* aktualizace z vydání proběhne v čistém WordPressu, aktualizace s pozměněným ZIPem nebo špatným podpisem se odmítne, všechny testy z kap. 23.11 jsou zelené, `security.yml` nehlásí zranitelnosti vysoké závažnosti, Plugin Check bez chyb.

**M12: Kampaně jako formuláře, add-ony bran a vydání 1.0.8** (zadání vlastníka 13. 12. 2026, `docs/donate-cz-pokracuj_v1.md`; postup a rozhodnutí v `docs/OPEN-QUESTIONS.md`, oddíl M12). Fáze: **F1** sjednocené štítky stavu, jedno pravidlo pro testovací dary podle režimu webu, filtr kampaně na Nástěnce, Fio – Bankovní převod v Nastavení → Platby; **F2** kampaň = formulář se shortcodem `[donate_cz_form id="…"]` a přepínačem „Přijímá dary“; **F3** štítky dárců; **F4** editor šablony ročního potvrzení s náhledem; **F5** návrh licenčního portálu (dokument, bez kódu); **F6** rozhraní platebních add-onů, samostatné add-ony GoPay, Comgate, ThePay, Pays, GP webpay a ČSOB a jejich správa v Nastavení → Platby (v jádře zůstává Stripe, PayPal a bankovní převod); **F7** vlastní blokový skladač formuláře kampaně. Každá fáze je samostatný commit na větvi `feat/m12`. *Akceptace:* `composer check` a `composer psalm-taint` zelené po každé fázi, každá hrozba z tabulky 23.1, které se změna dotkne, má test, změny zapsané v `CHANGELOG.md`, vydání `1.0.8` přes `bin/bump-version.php` (tag vytváří vlastník).

---

## 20. Zdroje (oficiální dokumentace, použij při implementaci)

- Stripe: Checkout pro předplatné `https://docs.stripe.com/billing/subscriptions/checkout`, webhooky `https://docs.stripe.com/billing/webhooks`
- PayPal: Subscriptions API `https://developer.paypal.com/docs/api/subscriptions/v1/`, webhooky `https://developer.paypal.com/api/rest/webhooks/`, události předplatného `https://developer.paypal.com/docs/subscriptions/webhooks`
- Pays: implementační manuál `https://pays.cz/docs/pays-implementacni-manual-platebni-brany.pdf`, vývojářská stránka `https://pays.cz/developers.asp` (testovací přístupy: testing@pays.cz, aktivace API: podpora@pays.cz)
- GoPay: `https://doc.gopay.com/` (sandbox `https://gw.sandbox.gopay.com/api`, produkce `https://gate.gopay.cz/api`)
- Comgate: `https://apidoc.comgate.cz/` (REST API, push notifikace, opakované platby)
- ThePay: `https://docs.thepay.eu/`, analytická dokumentace `https://www.thepay.eu/cs/navod-na-implementaci-platebni-brany/`, PHP klient `https://github.com/ThePay/api-client` (jen jako reference)
- GP webpay / Fio brána: dokumentace z portálu GP webpay; uživatelský manuál ECOMM Fio banky `https://www.fio.cz/docs/cz/ECOMM_uzivatelsky_manual.pdf`; testovací adresa `https://test.3dsecure.gpwebpay.com/pgw/order.do`
- ČSOB: `https://github.com/csob/paymentgateway/wiki`
- Fio API bankovnictví: `https://www.fio.cz/docs/cz/API_Bankovnictvi.pdf`
- Toret.cz přehled bran (zdroj výběru): `https://toret.cz/plugin/platby/platebni-brany/`
- Inspirace: `https://suredonation.com/`
- Verzování a vydávání: `https://semver.org/lang/cs/`, `https://keepachangelog.com/cs/`, `https://www.conventionalcommits.org/cs/`
- WordPress: hlavička `Update URI` a filtr `update_plugins_{hostname}` (Plugin Handbook, WordPress 5.8+), WordPress Plugin Check, Plugin Security (Plugin Handbook)
- GitHub: Actions security hardening, Private vulnerability reporting, Artifact attestations (dokumentace GitHub)

---

## 21. Věci, které musí dodat zadavatel (nezdržuj kvůli nim vývoj, použij testovací režimy a mock)

- Přístupové údaje k testovacím/sandbox účtům jednotlivých bran (Stripe, PayPal, Pays, GoPay, Comgate, ThePay, GP webpay/Fio, ČSOB).
- Údaje o příjemci darů (název, IČO, adresa, číslo účtu), logo, podpis/razítko.
- Zda je příjemce oprávněn k odpočtu darů a **schválené znění potvrzení** (konzultace s daňovým poradcem).
- Texty obchodních podmínek, souhlasů a zásad ochrany osobních údajů.
- Branding (barvy, font) pro výchozí předvolbu vzhledu.
- GitHub: název vlastníka (účet nebo organizace) a název repozitáře, zda bude veřejný, nebo soukromý (u soukromého token podle kap. 22.3), a ruční nastavení z `docs/GITHUB-SETUP.md` (ochrana větve, secret scanning, soukromé hlášení zranitelností, environment `release`).
- Podpisový klíč vydání (vygeneruje se skriptem `bin/make-signing-key.php`, soukromou část uloží zadavatel jako GitHub secret) a kontaktní e-mail pro hlášení zranitelností do `SECURITY.md`.

---

## 22. Verzování, vydávání a GitHub

### 22.1 Verzování

- **Sémantické verzování 2.0** (`MAJOR.MINOR.PATCH`, předvydání `-beta.1`, `-rc.1`):
  - `PATCH`: opravy chyb a bezpečnostní opravy bez změny chování a bez změny schématu DB,
  - `MINOR`: nové funkce zpětně kompatibilní (včetně přidávacích migrací DB),
  - `MAJOR`: nekompatibilní změny (odstranění hooků, REST endpointů, změna formátu šablon, nevratná migrace).
- **Jediný zdroj verze** je hlavička v `donate-cz.php`. Konstanta `DCZ_VERSION` se z ní odvozuje. Shodu s `readme.txt` (`Stable tag`), `package.json` a `composer.json` hlídá skript `bin/check-version.php` (spouští ho CI, rozdíl = chyba). Skript `bin/bump-version.php <nová-verze>` aktualizuje všechna místa najednou a doplní hlavičku v `CHANGELOG.md`.
- **Oddělené verze, které se nesmí zaměňovat:**
  - `dcz_version`: verze pluginu,
  - `dcz_db_version`: celé číslo verze schématu DB, jen roste,
  - `dcz_settings_version`: verze struktury nastavení,
  - `donate-cz/v1`: verze REST API (změna = nový namespace `v2`, starý zůstane po deprecation),
  - `@version` v hlavičce každé šablony ve `templates/` (admin upozorní, že přepsaná šablona v tématu je zastaralá),
  - `consent_text_version`: verze znění souhlasu (kap. 3.2).
- **Hlavička pluginu** obsahuje: `Plugin Name`, `Description`, `Version`, `Requires at least`, `Tested up to`, `Requires PHP`, `Author`, `License: GPL-2.0-or-later`, `Text Domain`, `Domain Path`, `Update URI` (kap. 22.3).
- **Migrace při aktualizaci:** pouze dopředu, idempotentní (opakované spuštění nic nerozbije), každá s číslem verze, spouštěné při `plugins_loaded` po porovnání `dcz_db_version`, s zámkem proti souběhu (dvě návštěvy současně). Při selhání migrace přejde plugin do **bezpečného režimu**: nezapne nové funkce, zobrazí chybu správci a **dál přijímá a ukládá webhooky do fronty**, aby se žádná platba neztratila; po opravě se fronta zpracuje.
- **Deprecation politika:** hooky, šablony, shortcode atributy a REST endpointy se označí `_deprecated_*` nejméně jedno `MINOR` vydání před odstraněním. Zpětně nekompatibilní změny se zapisují do `docs/UPGRADE.md`.
- **Minimální verze** WordPressu a PHP se zvyšují jen v `MINOR` nebo `MAJOR` vydání a vždy se uvedou v changelogu.
- **Changelog:** `CHANGELOG.md` ve formátu Keep a Changelog (česky; sekce Added, Changed, Deprecated, Removed, Fixed, **Security**). Changelog v `readme.txt` a text GitHub Release se generují z něj.
- **Commity:** Conventional Commits (`feat:`, `fix:`, `sec:`, `docs:`, `refactor:`, `test:`, `chore:`; `!` nebo `BREAKING CHANGE:` pro `MAJOR`). Release tagy `vX.Y.Z` jako anotované (podepsané, pokud má vývojář nastavený podpis commitů).

### 22.2 GitHub repozitář

**Pravidla pro tebe (Claude Code):**

1. Na začátku proveď `git init`, větev `main`, první commit se základní strukturou.
2. **Nevytvářej vzdálený repozitář a nic nepushuj**, dokud to uživatel výslovně nenařídí nebo nedodá URL. Poté přidej `origin` a pushni.
3. Před každým commitem zkontroluj `git diff --cached` na tajemství. Do repozitáře **nikdy** nepatří: API klíče, hesla, tokeny, soukromé klíče a PEM soubory, `wp-config.php`, `.env`, exporty s osobními údaji, reálná data dárců ve fixturách. Přidej pre-commit kontrolu (`gitleaks` přes skript v `.githooks/` a `git config core.hooksPath .githooks`, popsané v `CONTRIBUTING.md`).
4. Každý milník z kap. 19 = samostatná větev a PR (nebo commit na `main`, dokud repozitář nemá vzdálený protějšek) a po dokončení tag předvydání (`v0.1.0-beta.1` atd.).

**Soubory v repozitáři:** `README.md` (česky, stručně i anglicky), `LICENSE` (GPL-2.0-or-later), `CHANGELOG.md`, `CONTRIBUTING.md`, `SECURITY.md` (kap. 23.10), `.editorconfig`, `.gitignore`, `.gitattributes` (`export-ignore` pro vývojářské soubory, jednotné konce řádků), `.distignore`, `phpcs.xml.dist`, `phpstan.neon.dist`, `phpunit.xml.dist`, `composer.json` + `composer.lock`, `package.json` + lockfile, `.github/` (`CODEOWNERS`, `ISSUE_TEMPLATE/` pro chybu a návrh, `PULL_REQUEST_TEMPLATE.md` s bezpečnostním kontrolním seznamem, `dependabot.yml`, `workflows/`), `docs/GITHUB-SETUP.md`.

**`docs/GITHUB-SETUP.md`** musí obsahovat přesný postup, co si zadavatel nastaví ručně v GitHubu, protože to Claude Code nemůže (nebo nemá): ochrana větve `main` (povinný PR, povinné kontroly CI, zákaz force-push a mazání), Secret scanning + **Push protection**, Dependabot alerts a security updates, **Private vulnerability reporting**, výchozí oprávnění GitHub Actions jen pro čtení, povinné 2FA pro členy, volitelně povinné podepsané commity, vytvoření GitHub Environment `release` s povinným schválením, uložení tajných hodnot pro podepisování release (kap. 22.4).

**Větvení:** `main` je vždy ve stavu, ze kterého jde vydat verzi. Práce ve větvích `feat/…`, `fix/…`, `sec/…`. Větve `release/x.y` jen pro opravy starších řad.

**GitHub Actions** (workflow soubory v `.github/workflows/`):

1. `ci.yml` (PR a push): PHP lint, `phpcs`, `phpstan`, PHPUnit v matici **PHP 8.1, 8.2, 8.3, 8.4 × WordPress minimální a nejnovější × MySQL a MariaDB**, lint a build JS/CSS, kontrola verzí (`check-version`), kontrola i18n (`wp i18n make-pot` bez chyb), **Plugin Check**.
2. `security.yml` (PR, push, týdně): `gitleaks`, `composer audit`, `npm audit`, statická analýza s taint analýzou (Psalm taint nebo `phpcs-security-audit`), CodeQL pro JS, Dependency Review na PR.
3. `e2e.yml`: Playwright proti `wp-env` (na PR do `main` a před vydáním).
4. `release.yml` (spouští tag `v*.*.*`): ověří, že tag odpovídá verzi v hlavičce a `CHANGELOG.md`, spustí kompletní testy, sestaví produkční ZIP, spočítá SHA-256, podepíše (kap. 22.4), vytvoří GitHub Release (předvydání označí jako prerelease) a přiloží `donate-cz-X.Y.Z.zip`, `.sha256` a `.sig`; vytvoří build provenance (`actions/attest-build-provenance`).

**Zásady bezpečnosti workflow:** výchozí `permissions: contents: read`, zápis jen v jobu vydání; všechny cizí akce **připnout na SHA commitu**; žádné `pull_request_target` s checkoutem kódu z forku; tajné hodnoty se nepředávají buildům z forků; žádné `curl | bash`. **Dependabot** (`composer`, `npm`, `github-actions`) týdně.

**Obsah vydaného ZIPu:** kořenová složka `donate-cz/`, produkční `vendor/` (prefixované knihovny, optimalizovaný autoloader), sestavené assety, `languages/`, `templates/`, `readme.txt`, `LICENSE`. Nepatří tam: `tests/`, `.github/`, `bin/`, `node_modules/`, zdrojové soubory buildu, `phpunit*`, `phpcs*`, `phpstan*`, `docs/OPEN-QUESTIONS.md` (řídí `.distignore`). Na CI ověř, že ZIP vznikl bez dev souborů a že se dá nainstalovat a aktivovat v čistém WordPressu.

### 22.3 Aktualizace z GitHubu přímo v administraci WordPressu

Plugin nebude na wordpress.org, proto má **vestavěný malý updater** (výchozí zapnutý, vypnutelný konstantou `DCZ_DISABLE_UPDATER` nebo volbou v nastavení).

- Mechanismus: hlavička `Update URI: https://github.com/{vlastník}/donate-cz` a filtr `update_plugins_github.com` (WordPress 5.8+), plus `plugins_api` pro okno „Zobrazit podrobnosti“. Vlastníka repozitáře je třeba dodat (kap. 21). Alternativně dokumentuj použití pluginu Git Updater.
- Zdroj verzí: GitHub Releases API (nejnovější stabilní vydání; předvydání jen při zapnutém „beta kanálu“). Odpověď cachuj v transientu (cca 12 h), používej `ETag`/podmíněné dotazy, respektuj rate limit. Chyby jen tiše do logu, updater **nikdy neblokuje** administraci.
- **Ověření integrity před instalací (povinné):** stáhni výhradně asset ZIP z oficiálního vydání, ověř **SHA-256** a **podpis Ed25519** (veřejný klíč je součástí pluginu, ověření přes libsodium v `upgrader_pre_download` / `upgrader_source_selection`). Při neshodě aktualizaci zruš s jasnou chybou. Povoleny jen HTTPS a hostitelé `api.github.com`, `github.com`, `objects.githubusercontent.com`.
- **Soukromý repozitář:** token (fine-grained, jen čtení obsahu) výhradně v konstantě `DCZ_GITHUB_TOKEN` ve `wp-config.php`. Nikdy v databázi, nikdy v logu. Posílá se jen na `api.github.com`; při přesměrování na jiného hostitele se hlavička `Authorization` odstraní.
- **Žádná telemetrie:** updater neposílá žádné údaje o webu ani dárcích, jen dotaz na verzi.
- Metadata vydání mohou obsahovat příznak „bezpečnostní aktualizace“, který v adminu zobrazí výrazné upozornění. Automatické aktualizace respektují `auto_update_plugin`; pro `MAJOR` vydání se automaticky nezapínají.
- Před aktualizací upozornění na zálohu databáze. Po ní se spustí migrace a zobrazí výsledek ve „Stavu systému“. Návrat na starší verzi je ruční (nahrání ZIPu ze GitHub Releases); migrace jsou jen dopředné, proto před `MAJOR` aktualizací doporučit zálohu DB.

### 22.4 Podepisování vydání

- Vygeneruj dvojici klíčů Ed25519 skriptem `bin/make-signing-key.php`. **Veřejný klíč** vlož do pluginu, **soukromý klíč** nikdy nevkládej do repozitáře. Do GitHub Environment `release` ho uloží zadavatel jako secret. Skript vypíše, co s klíči dělat.
- `release.yml` podepisuje jen v prostředí `release` (s ručním schválením). Postup obnovy při úniku klíče (rotace veřejného klíče v další verzi, upozornění v adminu) zapiš do `SECURITY.md`.

---

## 23. Bezpečnost proti zneužití

Bezpečnost je akceptační kritérium každého milníku, ne samostatná dodatečná fáze. Tato kapitola je závazná a doplňuje kap. 6.2, 14 a 2.5.

### 23.1 Model hrozeb

| Hrozba | Povinné opatření | Ověření |
|---|---|---|
| **Card testing** (bot zkouší ukradené karty přes darovací formulář, nejčastější zneužití dárcovských pluginů) | Kap. 23.2 | unit + integrační test limitů |
| Podvržený webhook (útočník „zaplatí“ dar bez placení) | Ověření pravosti u každé brány, kap. 23.3 | test s neplatným podpisem u každé brány |
| Podvržená nebo opakovaná notifikace (replay) | Idempotence `dcz_events`, kontrola částky a měny, stavový automat | test duplicitního doručení |
| Manipulace s částkou/kampaní v požadavku | Server vždy přepočítá částku, limity, kampaň a metodu | test s pozměněným požadavkem |
| IDOR (cizí dar, potvrzení, předplatné, PDF přes uhodnuté ID) | Veřejně jen `public_id` (UUID) + autorizace vlastníka tokenem/sessionou, kap. 23.4 | test přístupu k cizímu záznamu |
| Zneužití přihlašovacího odkazu (únik tokenu, výčet e-mailů, brute force) | Kap. 23.4 | test expirace, jednorázovosti, neutrální odpovědi |
| Zneužití formuláře k rozesílání e-mailů cizím lidem | Limity e-mailů na adresu a IP, jen transakční zprávy, žádná volná pole v e-mailu | test limitů |
| XSS (jméno, zpráva, věnování, název kampaně, CSV import, výpis dárců) | Escapování při výstupu všude, `wp_kses` jen na schválené HTML, kap. 23.5 | test s payloady |
| SQL injection | Jen `$wpdb->prepare`, whitelist sloupců pro řazení a filtry | statická analýza + test |
| CSRF v adminu a portálu | Nonce + capability u každé akce, `SameSite` cookie | test bez nonce |
| Eskalace oprávnění | Vlastní capabilities, `permission_callback` na každém REST endpointu | test rolí |
| CSV/Excel formula injection v exportech | Prefix `'` u buněk začínajících `=`, `+`, `-`, `@`, tab, CR | unit test |
| Header/e-mail injection | Odstranění CR/LF ve všech hodnotách hlaviček a předmětu | unit test |
| Open redirect (`redirect`, `success_redirect_url`, `ReturnURL`) | Povolit jen vlastní doménu a explicitně schválené hostitele | test s cizí URL |
| SSRF (ARES, testovací volání, updater) | Pevně dané cílové hostitele, žádné URL z uživatelského vstupu, blokace privátních IP | test |
| Nahrání škodlivého souboru (PEM klíče, logo, CSV výpisu) | Kap. 23.5 | test |
| Únik tajemství (klíče bran, tokeny) | Šifrování, maskování, žádný výpis do logů ani chybových hlášek, kap. 23.6 | kontrola logů |
| Kompromitace dodavatelského řetězce a aktualizační cesty | Kap. 22.3, 22.4, 23.9 | CI kontroly |
| DoS (drahé veřejné endpointy, velké webhooky, velké reporty) | Kap. 23.8 | zátěžový a limitový test |
| Zneužití refundů a exportů zasvěceným uživatelem | Oddělené capabilities, potvrzení akce, audit log, notifikace správci | test + audit |

### 23.2 Ochrana proti card testingu (povinná, vrstvená)

1. **Minimální částka** online platby kartou: výchozí **100 Kč** (nastavitelné). Card testing často používá malé částky; nižší částky povol jen vědomým přepnutím s varováním.
2. **Rate limit** na vytvoření platby: na IP (hash), na e-mail, na zařízení (cookie/session token) a **globálně** na web (např. 10 pokusů/10 min/IP, 3 pokusy/10 min/e-mail, 60/hod/web; hodnoty nastavitelné). Překročení = HTTP 429 a log.
3. **Adaptivní captcha:** při podezřelé aktivitě (např. 3 neúspěšné platby z jedné IP nebo 10 neúspěšných za hodinu na webu) se automaticky vyžaduje Turnstile/hCaptcha/reCAPTCHA (pokud je nastaven), jinak se dočasně zablokuje vytváření nových plateb s informační hláškou.
4. **Detekce vzorců:** mnoho různých e-mailů z jedné IP/podsítě, stejná částka opakovaně, rychlé sledy zahájených a neúspěšných plateb, jednorázové e-mailové domény (volitelný seznam). Při detekci: dočasné zpomalení, upozornění správci e-mailem a v adminu.
5. **Nouzový vypínač** v adminu: „Pozastavit přijímání plateb kartou“ (jedním klikem), a automatické pozastavení při překročení nastaveného prahu neúspěšných plateb (výchozí zapnuto, s upozorněním správci).
6. Doporučení v adminu a dokumentaci: zapnout ochranu na straně brány (Stripe Radar a 3-D Secure, antifraud nástroje ostatních bran), omezit zemi.
7. Neúspěšné platby se nepřepočítávají na dárce jako „úspěch“. Žádný e-mail o „neúspěšné platbě“ na neověřené adresy při podezřelé aktivitě (zabrání zneužití plugin jako rozesílače).

### 23.3 Webhooky a platby

- Pravost ověřuj způsobem požadovaným každou bránou (Stripe: podpis a tolerance času nad **surovým tělem**; PayPal: ověření podpisu přes API; Pays: HMAC `hash` + kontrola částky; GoPay a Comgate: po notifikaci vždy aktivní dotaz na stav; GP webpay a ČSOB: ověření RSA podpisu veřejným klíčem banky). Porovnání tajných hodnot vždy `hash_equals()`.
- Notifikace s neplatným podpisem: HTTP 4xx, bez podrobností, log (bez těla s citlivými daty), počítadlo pro detekci útoku.
- Kontrola proti DB: částka, měna, identifikátor daru, režim (test/live) musí sedět; test notifikace nesmí změnit živý dar a naopak.
- Povolení konkrétních IP adres bran je **volitelné** (IP adresy se mění, proto nikdy jako jediná ochrana).
- Webhooky během výpadku DB nebo migrace: bezpečný režim s frontou (kap. 22.1), nikdy ztráta události.
- Velikost těla omezit (např. 256 kB), `Content-Type` ověřit, pouze očekávané HTTP metody, odpovědi bez echa vstupu.
- Zákaz měnit stav daru podle návratového přesměrování dárce nebo podle parametrů v URL.

### 23.4 Autorizace, přístup k datům a portál dárce

- Každý REST endpoint má `permission_callback` (nikdy `__return_true` bez zdůvodnění); veřejné endpointy mají rate limit a validaci schématu (`args` s `sanitize_callback` a `validate_callback`).
- Veřejné odkazy používají nehádatelné `public_id` (UUID v4) a tokeny z `random_bytes()` (min. 32 B), v DB jen **hash** (`hash('sha256')`), porovnání `hash_equals()`.
- **Přihlašovací odkaz dárce:** jednorázový, platnost max. 15 minut (nastavitelné), rate limit na vyžádání, neutrální odpověď bez ohledu na existenci e-mailu, a stejná doba odezvy. Odkaz s tokenem ve URL se při otevření **vymění** za session cookie a přesměruje se na čistou URL **bez tokenu**; stránka s tokenem má `Referrer-Policy: no-referrer`, `Cache-Control: no-store` a `X-Robots-Tag: noindex`, aby token neunikl přes referer, cache ani vyhledávače.
- Session dárce: vlastní cookie (`HttpOnly`, `Secure`, `SameSite=Lax`), v DB jen hash, krátká platnost s posuvnou expirací, rotace po přihlášení, odhlášení ji ruší.
- Citlivé akce dárce (zrušení předplatného, změna částky, stažení potvrzení) znovu ověří vlastnictví záznamu na serveru a zapíší se do audit logu.
- Stahování PDF potvrzení jen přes autorizovaný endpoint (dárce s platnou session nebo uživatel s capability); soubory na disku jsou mimo veřejnou cestu a mají nenapodobitelné názvy. Ochrana proti path traversal (žádná cesta ze vstupu).
- Admin: nonce + capability + kontrola vlastnictví, citlivé akce (refund, export, odhalení údajů bran, mazání) vyžadují potvrzení a zapisují se do **audit logu** (kdo, co, kdy, IP hash). Doporučení pro správce: 2FA pro všechny administrátory.
- Správce nikdy nevidí plné tajné klíče bran zpět (jen maskované); změna klíče vyžaduje opětovné zadání.

### 23.5 Vstupy, výstupy a soubory

- Pravidlo: **validuj při vstupu, escapuj při výstupu.** Každá hodnota z DB se při vykreslení escapuje dle kontextu (HTML, atribut, URL, JS, CSS, e-mail, PDF).
- Pole zadávaná dárcem (jméno, zpráva, věnování, firma) jsou prostý text, délkové limity, odstranění řídicích znaků. Pole, která se veřejně zobrazují (seznam dárců), jsou escapována a respektují anonymitu a souhlas se zveřejněním.
- Šablony e-mailů a PDF: vkládání proměnných jen přes `SmartTags` s escapováním; zákaz spouštění PHP z šablon editovaných v adminu.
- Exporty CSV: ochrana proti formula injection (kap. 23.1), UTF-8 BOM, bez nebezpečných hlaviček.
- Nahrávané soubory: `wp_check_filetype_and_ext`, whitelist přípon a MIME, limit velikosti, uložení **mimo webroot** nebo do chráněné složky s `.htaccess`/`index.php` a bez možnosti spuštění; PEM klíče a CSV výpisy po zpracování smazat nebo uložit šifrovaně; názvy souborů generovat vlastní.
- PDF generátor: zakázat načítání vzdálených zdrojů a PHP v šablonách (u Dompdf `isRemoteEnabled=false`, `isPhpEnabled=false`), fonty a obrázky jen lokální.
- Žádné `unserialize()` na uživatelských datech (JSON), žádné `eval`, `extract`, `create_function`, žádné volání shellu.
- Přesměrování: jen na vlastní doménu a schválený seznam (`wp_safe_redirect` + `allowed_redirect_hosts`).
- Odchozí HTTP volání: pevný seznam hostitelů, časový limit, ověřování TLS vždy zapnuté (nikdy `sslverify=false`), velikost odpovědi omezená, `wp_safe_remote_*` tam, kde jde URL ovlivnit uživatelem.

### 23.6 Tajemství a kryptografie

- Úložiště tajemství: šifrování libsodium (`sodium_crypto_secretbox`) s klíčem odvozeným z `wp_salt()` a **doplňkovým klíčem v konstantě `DCZ_ENCRYPTION_KEY`** (doporučeno). Podpora rotace klíče (verze šifry v hlavičce hodnoty). Bez libsodium varovat; nikdy nešifrovat vlastní „domácí“ algoritmus.
- Konstanty ve `wp-config.php` mají přednost před DB (kap. 2.5).
- Logy: maskovat tajemství, čísla karet nikdy neexistují, e-maily a jména jen tam, kde je to nutné; ladicí režim nesmí logovat těla požadavků s tajemstvím.
- Náhodnost jen `random_bytes()` / `wp_generate_password(…, true, true)`; hashe pro tokeny SHA-256; hesla se v pluginu nepoužívají.
- Soukromé klíče bran (GP webpay, ČSOB): šifrovaně v DB nebo jako cesta k souboru mimo webroot; při zobrazení stavu jen otisk (fingerprint) a datum expirace certifikátu s upozorněním předem.

### 23.7 Hlavičky a prohlížeč

- Odpovědi REST a stránek s osobními údaji (portál, poděkování s údaji k převodu): `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, `Referrer-Policy` (`no-referrer` u stránek s tokenem, jinak `strict-origin-when-cross-origin`).
- Portál nesmí jít vložit do cizího iframe (`frame-ancestors 'self'`/`X-Frame-Options: SAMEORIGIN`).
- Frontend kód nesmí vyžadovat `unsafe-eval`; inline skripty minimalizovat a podporovat **CSP nonce** přes filtr (kvůli webům s přísnou CSP). Dokumentuj domény, které je třeba povolit (brány, Turnstile).
- Žádné ukládání osobních údajů do `localStorage`; u rozpracovaného formuláře jen `sessionStorage` bez e-mailu a citlivých dat, nebo vůbec.
- Cookie jen nezbytné (session portálu, anti-spam token); popsat v zásadách soukromí.

### 23.8 Odolnost proti přetížení

- Veřejné endpointy jsou levné (žádné těžké dotazy), mají rate limit a limit velikosti těla. Reporty a exporty běží v dávkách s časovým limitem a jen pro oprávněné.
- Webhooky vyřizuj rychle (ověř, ulož, odpověz; těžší práci až po odpovědi nebo z fronty), aby brána neopakovala.
- Indexy na sloupcích, podle kterých se vyhledává (`public_id`, `variable_symbol`, `gateway_payment_id`, `email`, `status`, `created_at`).
- Čištění: automatické mazání starých logů, expirovaných tokenů, sessions a rate-limit záznamů.

### 23.9 Dodavatelský řetězec a build

- Minimum závislostí (kap. 2.3), vše přes **lockfile**, pravidelné `composer audit` / `npm audit` v CI, Dependabot, kontrola licencí.
- Produkční závislosti prefixované (Strauss/PHP-Scoper), aby nekolidovaly s jinými pluginy ani nepřebíraly jejich zranitelné verze.
- GitHub Actions připnuté na SHA, minimální oprávnění, žádné tajné hodnoty v PR z forků (kap. 22.2). Reprodukovatelný build ZIPu, build provenance a podpis (kap. 22.4).
- Žádný kód stahovaný za běhu z internetu, žádné vzdálené skripty a fonty, žádný telemetrický kód.

### 23.10 Monitorování, audit a hlášení zranitelností

- **Audit log** (nelze editovat z UI): přihlášení do portálu, změny nastavení bran a tajemství (bez hodnot), refundy, exporty, ruční označení plateb, mazání a anonymizace, změny rolí, selhání ověření webhooků. Retence nastavitelná.
- **Upozornění správci** e-mailem: opakovaná neplatná notifikace, aktivace automatického pozastavení plateb, změna nastavení brány, nový admin účet s oprávněním pluginu, vypršení certifikátu/tokenu.
- **`SECURITY.md`:** jak nahlásit zranitelnost (GitHub Private Vulnerability Reporting a kontaktní e-mail), co se stane dál (potvrzení do 72 hodin, cíl opravy kritických chyb do 14 dní), podporované verze (aktuální `MINOR` a předchozí), koordinované zveřejnění, odměny žádné, postup při úniku podpisového klíče.
- **Postup bezpečnostního vydání:** oprava v soukromé větvi/advisory → `PATCH` vydání → záznam v sekci **Security** v `CHANGELOG.md` → GitHub Security Advisory (a CVE u závažných chyb) → příznak „bezpečnostní aktualizace“ v metadatech vydání (kap. 22.3).

### 23.11 Bezpečnostní testy a akceptace

Součástí CI a každého milníku. Pro každý řádek tabulky v kap. 23.1 musí existovat automatizovaný test. Dále:

- statická analýza s taint analýzou bez neřešených nálezů vysoké závažnosti, `phpcs` pravidla pro bezpečnost (escapování, nonce, SQL) bez chyb,
- test, že **žádný** neautorizovaný požadavek neprojde na admin AJAX/REST akce (průchod všemi registrovanými endpointy se rolemi: anonym, dárce, editor, správce),
- fuzz/negativní testy veřejných endpointů (špatné typy, extrémní délky, Unicode, vícenásobné parametry),
- kontrola, že v logu ani v exportu nejsou tajemství,
- ruční penetrační kontrolní seznam před vydáním verze 1.0 (zadavatel může pověřit nezávislou revizi), dokumentovaný v `docs/SECURITY-CHECKLIST.md`.

### 23.12 Doporučení pro provoz (do dokumentace pro zadavatele)

Dvoufázové ověření pro všechny administrátory, WAF/Cloudflare s pravidly proti botům na stránku s formulářem, omezené (restricted) API klíče bran, zapnutý Stripe Radar, pravidelné zálohy databáze včetně `dcz_*` tabulek, aktuální WordPress a PHP, HTTPS všude (HSTS), omezení přístupu k `wp-login.php`, pravidelná kontrola nespárovaných plateb a audit logu.

---

## Příloha A: Co přebíráme ze SureDonation a jak to řešíme

| SureDonation | Donate CZ |
|---|---|
| Typy kampaní (opakovaná, mimořádná, roční výzva, pocta, komunitní) | `type` kampaně (kap. 3.1), mění texty/variantu vzhledu |
| Neomezený počet kampaní, cíl v penězích nebo počtu darů, progress bar | Ano (3.1, `[donate_progress]`) |
| Duplikace kampaní | Ano |
| Analytika kampaně (plnění cíle, zaplaceno/čeká, trendy, týdenní přehled, tržby podle formuláře) | Ano (5, 11) |
| Stavy darů: zaplaceno, čeká, vráceno, opuštěno | Ano + `failed`, `cancelled`, `awaiting_transfer`, `partially_refunded` |
| Formuláře v Gutenbergu, vícekrokové, předvolené/vlastní částky, anonymní dary, barvy, zobrazení polí | Shortcode jako primární, blok jako obal, vícekrokový průvodce, předvolby vzhledu (6, 12, 13) |
| Honeypot proti spamu | Ano + rate limit + volitelný captcha (6.2) |
| Opakované dary (Pro), správa dárcem, upozornění na neúspěšné platby, sledování opakovaných příjmů | Ano, jen měsíčně (8), MRR v reportech (11) |
| Profily dárců, historie, štítky, poznámky, doživotní hodnota, export CSV | Ano (3.2, 5) |
| Vrácení platby z nástěnky | Ano (u bran, které to podporují) |
| Automatické vytvoření účtů dárců (nebo anonymita) | Volitelné, výchozí vypnuto (9) |
| Stripe, PayPal, offline dary (převod, hotovost) | Stripe, PayPal + česká sada bran + převod/QR s automatickým párováním |
| Dárce hradí poplatky (procento + pevná částka na bránu) | Ano (4) |
| Více měn | **Ne** (jen CZK) |
| E-maily s chytrými značkami, šablony | Ano (14.3) |
| PDF potvrzení (Pro) | Ano, rozšířené o české daňové potvrzení o daru (10) |
| Dárcovský portál s přihlášením odkazem (Pro) | Ano (9) |
| Blok pro sdílení kampaně | `[donate_share]` + blok |
| Migrace z GiveWP, import CSV | **Mimo rozsah** (nový plugin bez importu); CSV import jen u bankovních pohybů |
| WordPress Abilities API / MCP | Mimo rozsah (volitelný pozdější milník) |
| Plánované: peer-to-peer | Mimo rozsah |
