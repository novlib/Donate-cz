# Bezpečnostní kontrolní seznam před vydáním

Ruční penetrační kontrola podle kap. 23.11 zadání. Projděte ji před vydáním **1.0.0** a potom před každým `MINOR` vydáním. Kontrolu může provést zadavatel nebo nezávislý revizor.

Kontroly dělejte na **zkušebním webu** (kopie bez skutečných dárců) s platebními branami v **testovacím režimu**. Nikdy nepoužívejte skutečné osobní údaje ani ostré klíče. Výsledek každého bodu zapište (OK / nález / netýká se) a nálezy řešte podle `SECURITY.md`.

## 1. Automatické kontroly (musí být zelené)

- [ ] Workflow `CI`: lint PHP 8.1–8.4, `composer check` (verze, phpcs, phpstan úroveň 6, PHPUnit), sestavení a ověření ZIPu.
- [ ] Workflow `Security`: Psalm taint analýza bez nálezů, `composer audit` a `npm audit` bez vysoké závažnosti, gitleaks bez nálezů, CodeQL bez otevřených upozornění.
- [ ] Plugin Check (oficiální plugin WordPress.org) na zkušebním webu bez chyb.
- [ ] Testy z kap. 23.11 jsou součástí PHPUnit: každá řádka tabulky 23.1 má test (přehled níže), průchod endpointy podle rolí (`tests/unit/Security/EndpointSweepTest.php`), fuzz testy (`PublicEndpointFuzzTest.php`), kontrola tajemství v logu a datech (`SecretLeakTest.php`, `HttpClientTest.php`).

### Mapa hrozeb (kap. 23.1) na automatické testy

| Hrozba | Hlavní testy |
|---|---|
| Card testing | `Security/CardGuardTest` (včetně Turnstile a nouzového vypínače), `Donations/DonationFlowTest` (limity) |
| Podvržený webhook | testy `forged`/`invalid_signature` u každé brány v `tests/unit/Payments/`, `Rest/WebhookTest`, `Security/SecurityMonitorTest` |
| Opakovaná notifikace (replay) | `DonationFlowTest::test_duplicate_notification_is_processed_once`, `Banking/BankMatchingTest` |
| Manipulace s částkou/kampaní | `DonationFlowTest::test_manipulated_request_is_rejected`, `PublicEndpointFuzzTest`, `Forms/FormBuilderFlowTest` (pole mimo formulář, neplatné hodnoty), `Forms/FormOfferTest` (pevná částka a částka z pole, frekvence a metody formuláře) |
| IDOR | `Portal/PortalTest`, `Receipts/ReceiptDeliveryTest`, `Rest/RestApiTest` |
| Zneužití přihlašovacího odkazu | `Portal/PortalTest` (expirace, jednorázovost, neutrální odpověď, limity kódu) |
| Rozesílání e-mailů cizím lidem | `DonationFlowTest` (limit na e-mail), `Banking/TransferFlowTest`, `PortalTest` |
| XSS | `DonationFlowTest::test_xss_payloads_are_stored_as_plain_text`, testy escapování v `Frontend/`, `Admin/`, `Emails/`, `Forms/FormSchemaTest` a `Forms/FormBuilderFlowTest` (atributy bloků, vlastní CSS, HTML) |
| SQL injection | phpcs (`WordPress.DB`), Psalm taint, whitelist filtrů v `Admin/DonationAdminTest`, `Donors/DonorsTest`, `Core/SchemaTest` |
| CSRF | `Admin/*Test` (nonce), `EndpointSweepTest` |
| Eskalace oprávnění | `EndpointSweepTest`, `Admin/AdminSecurityTest`, `Core/CapabilitiesTest` |
| Formula injection v CSV | `Donors/DonorsTest::test_csv_cells_cannot_run_formulas`, `Donors/DonorsTest::test_donation_export_has_the_form_fields_column` |
| Header/e-mail injection | `Emails/EmailsTest` |
| Open redirect | `Security/SecurityPrimitivesTest`, `Rest/RestApiTest`, testy bran (cizí hostitel) |
| SSRF | `HttpClientTest`, `Donors/AresLookupTest`, `Updates/UpdaterTest` |
| Škodlivý soubor (PEM, CSV) | `Security/RsaKeyTest`, `Admin/GatewayKeyFieldsTest`, `Http/SoapXmlTest`, `Banking/StatementImportTest` |
| Únik tajemství | `SecretLeakTest`, `Core/LoggingTest`, `Core/SettingsTest`, `DistBuilderTest` |
| Dodavatelský řetězec a aktualizace | `Updates/UpdaterTest`, `DistBuilderTest`, `RepositoryHygieneTest`, workflow `Security` |
| DoS | `Rest/RestApiTest` (velikost těla), limity v `DonationFlowTest`, `WebhookTest`, `PublicEndpointFuzzTest` |
| Zneužití refundů a exportů | `Admin/DonationAdminTest`, `Donors/DonorsTest` (audit, oprávnění) |

## 2. Přihlášení a role

- [ ] Vytvořte uživatele s rolemi *Odběratel*, *Autor*, *Editor* a *Správce darů*. Pod každým zkuste otevřít všechny stránky menu Donate CZ přímou adresou (`wp-admin/admin.php?page=donate-cz-…`). Mimo vlastní oprávnění musí přijít chyba 403.
- [ ] Jako *Editor* odešlete formulář refundu, exportu CSV a nastavení bran zkopírovaný z účtu správce (stejná pole, vlastní nonce). Akce se nesmí provést.
- [ ] Změňte roli uživatele na *Administrátor* nebo *Správce darů*: správci přijde e-mail a v auditním logu je záznam `user.role_set`.
- [ ] Změňte klíč brány: správci přijde e-mail a audit obsahuje jen názvy polí, žádné hodnoty.

## 3. Veřejný formulář a platby

- [ ] V nástrojích prohlížeče změňte v požadavku částku, kampaň, metodu a frekvenci na nepovolené hodnoty. Dar se nevytvoří, nebo má částku přepočítanou serverem.
- [ ] Otevřete návratovou adresu z brány s `?status=paid` nebo cizím ID daru. Stav daru se nezmění.
- [ ] Pošlete na adresu webhooku každé brány požadavek s neplatným podpisem (např. `curl` s vymyšleným tělem). Odpověď je 4xx, dar zůstane beze změny, v auditu je `webhook.invalid`.
- [ ] Odešlete formulář 30× rychle za sebou. Zapne se limit (429) a po dalších pokusech přijde správci upozornění.
- [ ] Zapněte nouzový vypínač plateb kartou (Donate CZ → Ochrana plateb). Formulář nabídne jen převod a obnovení funguje.
- [ ] Do jména, zprávy a věnování vložte `<script>alert(1)</script>` a `"><img src=x onerror=alert(1)>`. Text se všude (stránka poděkování, výpis dárců, administrace, e-maily, PDF, CSV) zobrazí jako obyčejný text.

## 4. Dárcovský portál

- [ ] Přihlašovací odkaz funguje jen jednou a po 30 minutách přestane platit.
- [ ] Neznámý e-mail dostane stejnou odpověď jako známý (bez výčtu adres).
- [ ] Po přihlášení zkuste v požadavku změnit ID předplatného nebo potvrzení na cizí. Akce se odmítne.
- [ ] Odkaz na správu měsíčního daru z e-mailu nejde použít pro jiný dar (změna ID v adrese).

## 5. Soubory a tajemství

- [ ] Adresa složky s potvrzeními (`wp-content/uploads/donate-cz/private/receipts/…`) vrací 403 nebo 404. Stav systému hlásí „OK“.
- [ ] Log (Nástroje → Log) a export CSV neobsahují klíče bran, tokeny, celé IP adresy ani hesla.
- [ ] V administraci jsou tajné klíče jen maskované (poslední 4 znaky), PEM klíče jen jako otisk.
- [ ] Import bankovního výpisu odmítne soubor s jinou příponou, příliš velký soubor a soubor s jiným obsahem, než odpovídá formátu.

## 6. Aktualizace

- [ ] Aktualizace z GitHub Releases proběhne v čistém WordPressu (zkušební web s předchozí verzí).
- [ ] Ručně upravený ZIP (změněný jeden soubor) a ZIP s jiným podpisem updater odmítne s chybou v logu.
- [ ] Vydání se sekcí `### Security` v poznámkách zobrazí v administraci výrazné upozornění.
- [ ] Automatická aktualizace nepřeskočí na novou verzi `MAJOR`.

## 7. Provoz

Ověřte doporučení z kap. 23.12 (viz `SECURITY.md`, oddíl Doporučení pro provoz webu): dvoufázové ověření správců, WAF, omezené API klíče, Stripe Radar, zálohy, HTTPS.

## Záznam kontroly

| Datum | Verze | Kdo | Výsledek | Poznámka |
|---|---|---|---|---|
| | | | | |
