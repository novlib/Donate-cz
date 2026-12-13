# Platební brány

Návod na nastavení platebních bran v pluginu Donate CZ. Tajné údaje (klíče) se zadávají v administraci **Donate CZ → Nastavení → Platby** nebo jako konstanty ve `wp-config.php` (konstanta má přednost). V databázi se ukládají šifrovaně a v administraci se zobrazují jen maskované.

Puntík u názvu brány ukazuje stav údajů pro **aktuální** platební režim: zelený plný = připraveno, oranžový poloviční = částečně, červený kroužek = nenastaveno. Po najetí myší se zobrazí, které údaje chybějí nebo nemají očekávaný formát. Zapnutí brány ve Způsobech platby je samostatné nastavení.

## Šifrovací klíč `DCZ_ENCRYPTION_KEY` (doporučeno)

Tajné údaje bran se šifrují klíčem odvozeným ze solí WordPressu (`AUTH_SALT`, `SECURE_AUTH_SALT`). Konstanta `DCZ_ENCRYPTION_KEY` ve `wp-config.php` k nim přidá vlastní tajný klíč, takže únik databáze a solí sám nestačí.

- **Formát:** libovolný tajný text o délce alespoň 32 znaků. Doporučujeme **64 hexadecimálních znaků** (`0–9`, `a–f`) = 32 náhodných bajtů. Takový klíč nepotřebuje v PHP žádné escapování. Plugin z hodnoty odvodí 256bitový klíč (HMAC-SHA-256), na kódování tedy nezáleží.
- **Vygenerování:** nejsnáze v **Donate CZ → Nástroje → Stav systému** tlačítkem **Vygenerovat klíč** v řádku „Šifrování tajných údajů“. Odkaz na generátor je i v **Nastavení → Bezpečnost**.
  - Generátor vidí jen administrátor (oprávnění `manage_options`) a jen dokud konstanta chybí.
  - Klíč vytvoří **váš prohlížeč** (`crypto.getRandomValues()`, 32 náhodných bajtů = 64 hexadecimálních znaků). Neodesílá se na server, nikam se neukládá a po opuštění stránky zmizí.
  - Pod tlačítkem je hotový řádek `define( … );` s tlačítkem **Kopírovat**.
  - Bez HTTPS generátor varuje: přes nezabezpečené připojení klíč negenerujte (stránku by mohl někdo po cestě změnit).
  - ![Generátor klíče ve Stavu systému](screens/tools-encryption-key.png)
  - Na příkazové řádce: `openssl rand -hex 32` nebo `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.
- **Vložení:** do `wp-config.php` nad řádek `/* That's all, stop editing! Happy publishing. */` (česky „To je vše, dál neupravujte“):

  ```php
  define( 'DCZ_ENCRYPTION_KEY', '…64 hexadecimálních znaků…' );
  ```

- **Zálohujte** klíč do správce hesel. **Každý web má mít vlastní klíč**, stejný klíč na více webech nepoužívejte.
- Po vložení **obnovte Stav systému**: u „Šifrování tajných údajů“ se ukáže OK (u krátkého klíče varování) a generátor zmizí. Místo něj Stav systému i Nastavení → Bezpečnost jen oznámí, že klíč je nastaven, a připomenou, že změna klíče znamená znovu zadat uložené tajné údaje bran.
- Klíče uložené před přidáním konstanty zůstanou čitelné.
- **Klíč pak už neměňte ani nemažte:** uložené tajné údaje by nešly dešifrovat. Výměna: starou hodnotu přesuňte do `DCZ_ENCRYPTION_KEY_PREVIOUS`, novou dejte do `DCZ_ENCRYPTION_KEY`, znovu uložte klíče bran v Nastavení → Platby a potom `DCZ_ENCRYPTION_KEY_PREVIOUS` odstraňte.
- Klíč patří jen do `wp-config.php` (nikdy do repozitáře, e-mailu ani zálohy dostupné třetím stranám). Zálohujte ho spolu se `wp-config.php`.

## Složka potvrzení `DCZ_RECEIPTS_DIR` (doporučeno)

PDF potvrzení o daru se bez konstanty ukládají do `wp-content/uploads/donate-cz/private/receipts/`, chráněné souborem `.htaccess`. Server nginx `.htaccess` nečte, proto doporučujeme složku **mimo webový kořen**:

1. Vytvořte složku vedle webového kořene, například `/srv/www/example.cz/dcz-receipts` (ne uvnitř `www` nebo `public_html`).
2. Povolte do ní zápis uživateli, pod kterým běží PHP.
3. Do `wp-config.php` nad řádek „That's all, stop editing!“ vložte řádek s **absolutní** cestou:

   ```php
   define( 'DCZ_RECEIPTS_DIR', '/srv/www/example.cz/dcz-receipts' );
   ```

4. V **Nástroje → Stav systému** zkontrolujte řádek „Složka potvrzení“. Každá hláška uvádí cestu, kterou plugin zjistil:

| Hláška | Co udělat |
|---|---|
| Konstanta DCZ_RECEIPTS_DIR není ve wp-config.php nastavená (PHP ji nevidí) | Zkontrolujte název (velká písmena, `RECEIPTS`) a že řádek je nad „That's all, stop editing!“ ve stejném `wp-config.php`, který načítá web. Konstantu s podobným názvem plugin vyjmenuje. |
| … je definovaná, ale prázdná / musí být absolutní cesta | Zadejte celou cestu začínající `/`. |
| PHP nesmí otevřít složku …: je mimo nastavení open_basedir | Hosting omezuje PHP na vybrané složky. Přidejte složku do `open_basedir` (administrace hostingu, nastavení PHP), nebo zvolte složku v povolené cestě. |
| Složka … neexistuje | Vytvořte ji, nebo opravte cestu. |
| PHP nemůže zapisovat do složky … | Nastavte vlastníka nebo práva složky pro uživatele PHP. |
| … ukazuje dovnitř webového kořene | Složka funguje, ale bezpečnější je složka mimo web. Plugin zkusí soubor stáhnout přes HTTP; když to jde, hlásí chybu. |
| Potvrzení jsou uložená mimo webový kořen v … | V pořádku. |

Upozornění na Nástěnce se po změně `wp-config.php` obnoví hned (dřív platil uložený výsledek až 12 hodin). Dříve vystavená potvrzení plugin nepřesouvá: zůstávají ve staré složce, nové se ukládají do nové.

## Stripe (platba kartou, Apple Pay, Google Pay)

Plugin používá hostovanou platební stránku **Stripe Checkout**. Dárce vyplní formulář na webu, zaplatí na stránce Stripe a vrátí se na stránku poděkování. Data karty se webu vůbec nedotknou (PCI DSS SAQ A).

### 1. Klíče

1. V administraci Stripe otevřete **Developers → API keys**.
2. Pro testování použijte klíče testovacího režimu (`sk_test_…` nebo `rk_test_…`), pro ostrý provoz klíče ostrého režimu (`sk_live_…` nebo `rk_live_…`).
3. Pro ostrý provoz doporučujeme **omezený klíč** (restricted key) jen s nutnými právy: zápis pro Checkout Sessions a Refunds, čtení pro Payment Intents (viz `OPEN-QUESTIONS.md`, bod 44).
4. Klíč vložte do pole „Tajný klíč (testovací režim)“ nebo „Tajný klíč (ostrý režim)“. Případně ho nastavte ve `wp-config.php`:

```php
define( 'DCZ_STRIPE_TEST_SECRET_KEY', 'sk_test_…' );
define( 'DCZ_STRIPE_LIVE_SECRET_KEY', 'rk_live_…' );
```

Klíč testovacího režimu nikdy nefunguje v ostrém režimu a naopak. Režim se přepíná v **Donate CZ → Nastavení → Obecné → Organizace → Platební režim**.

### 2. Webhook

Stav daru se mění jen podle ověřené notifikace (webhooku) od Stripe, nikdy podle návratu dárce na web.

**Propojení jedním klíčem (doporučeno).** V **Donate CZ → Nastavení → Platby → Stripe** vložte klíč do pole „Tajný nebo omezený klíč“ a stiskněte **Propojit se Stripe**. Plugin pak sám:

- ověří klíč u Stripe a zobrazí název účtu;
- vytvoří webhook tohoto webu se všemi událostmi níže;
- uloží šifrovaně klíč i podpisový klíč `whsec_…`.

Testovací klíč propojí testovací režim, ostrý klíč ostrý režim. Svůj starší webhook plugin nejdřív smaže, takže nevznikají duplicity. Klíč musí mít právo zápisu pro **Webhook Endpoints**; po propojení ho můžete odebrat (viz `OPEN-QUESTIONS.md`, bod 162). Tlačítko **Odpojit** webhook ve Stripe smaže a odstraní uložené klíče aktuálního režimu. U lokálního webu bez HTTPS Stripe webhook nevytvoří; pak postupujte ručně.

**Ruční nastavení:**

1. V administraci **Donate CZ → Nastavení → Platby → Stripe** zkopírujte **URL webhooku**, například `https://vas-web.cz/wp-json/donate-cz/v1/webhook/stripe`.
2. V administraci Stripe otevřete **Developers → Webhooks → Add endpoint** a vložte tuto adresu.
3. Vyberte tyto události:
   - `checkout.session.completed`
   - `checkout.session.async_payment_succeeded`
   - `checkout.session.async_payment_failed`
   - `checkout.session.expired`
   - `invoice.paid` (měsíční dary)
   - `invoice.payment_failed` (měsíční dary)
   - `customer.subscription.deleted` (měsíční dary)
   - `charge.refunded`
4. Zkopírujte **Signing secret** (začíná `whsec_`) do pole „Podpisový klíč webhooku“ pro odpovídající režim, nebo ho nastavte konstantou `DCZ_STRIPE_TEST_WEBHOOK_SECRET` / `DCZ_STRIPE_LIVE_WEBHOOK_SECRET`.

Testovací a ostrý režim mají v administraci Stripe **samostatné webhooky a samostatné podpisové klíče**.

Jakmile jsou klíč i podpisový klíč vyplněné, u brány se zobrazí stav „Připraveno“. Pak lze v **Nastavení → Platby → Platební metody** přiřadit způsob „Karta“ bráně Stripe.

### 3. Vyzkoušení v testovacím režimu

- Úspěšná platba: karta `4242 4242 4242 4242`, libovolné budoucí datum a CVC.
- Zamítnutá platba: karta `4000 0000 0000 0002`.
- 3-D Secure: karta `4000 0027 6000 3184`.

V testovacím režimu se ve formuláři správcům zobrazuje upozornění „Testovací režim: neprobíhají skutečné platby“ a testovací dary jsou v seznamu darů označené.

### 4. Co plugin kontroluje

- Podpis každé notifikace (HMAC-SHA256, tolerance 5 minut proti přehrání starých zpráv).
- Částku, měnu, režim (test/ostrý) a ID platby proti daru uloženému na serveru. Podvržená částka je odmítnuta.
- Každou událost zpracuje jen jednou; opakované doručení nic nezdvojí a e-mail se nepošle podruhé.
- Minimální platba kartou přes Stripe je 15 Kč. Výchozí minimum pluginu je 100 Kč kvůli ochraně proti testování kradených karet.

### 5. Refundace

Na detailu daru v **Donate CZ → Dary** lze vrátit celou platbu nebo její část. Vrácení vyžaduje oprávnění „vracet platby“ a potvrzení zaškrtávacím políčkem a zapíše se do auditního logu. Refundace provedená přímo v administraci Stripe se do pluginu propíše přes událost `charge.refunded`. Dárce dostane e-mail o vrácení (lze vypnout v **Donate CZ → E-maily**).

### 6. Měsíční dary

Měsíční dar se zakládá také přes Stripe Checkout (režim předplatného, Stripe Billing). Částku stanoví plugin, v administraci Stripe není potřeba zakládat produkty ani ceny. Stripe pak strhává platby sám, každý měsíc ve stejný den.

- Každá zaplacená faktura (`invoice.paid`) se v pluginu zapíše jako nový dar. První faktura zaplatí první dar.
- Neúspěšnou platbu (`invoice.payment_failed`) Stripe opakuje podle nastavení **Billing → Revenue recovery → Retries** (Smart Retries). Plugin předplatné označí „po splatnosti“. Dárce dostane e-mail po každém neúspěšném pokusu, správce jen po prvním. Vlastní opakování plugin nepřidává.
- Když Stripe po vyčerpání pokusů předplatné zruší (`customer.subscription.deleted`), zruší se i v pluginu. V nastavení Retries doporučujeme na konci zvolit **zrušit předplatné**.
- Zrušení z pluginu (dárce v portálu, správce v **Donate CZ → Měsíční dary**) předplatné zruší i ve Stripe.
- Změna částky z odkazu pro správu upraví cenu předplatného ve Stripe bez poměrného doúčtování (`proration_behavior=none`). Nová částka platí od další platby a dárce nic neschvaluje.
- Refundace platby měsíčního daru funguje stejně jako u jednorázového daru.

### Řešení potíží

- **Dar zůstává ve stavu „čeká na platbu“:** zkontrolujte v administraci Stripe u webhooku, jestli se notifikace doručují (odpověď 200). Odpověď 400 znamená špatný podpisový klíč (nebo klíč jiného režimu). Podrobnosti najdete v **Donate CZ → Nástroje → Log**.
- **„Online dary teď nejsou k dispozici“:** brána není nastavená pro aktuální režim, nebo jí není přiřazený žádný způsob platby.
- **E-maily nechodí:** použijte SMTP plugin a v **Donate CZ → E-maily** si pošlete testovací e-mail.

## PayPal

Jednorázový dar se platí přes **PayPal Orders v2**: dárce dar schválí na stránce PayPal a plugin platbu dokončí (capture) na serveru. Měsíční dar používá **PayPal Subscriptions** a PayPal pak strhává platby sám.

### 1. Aplikace a klíče

1. Přihlaste se na [developer.paypal.com](https://developer.paypal.com) a v **Apps & Credentials** vytvořte aplikaci typu „Merchant“. Testovací (Sandbox) a ostrý (Live) režim mají samostatné aplikace.
2. Zkopírujte **Client ID** a **Secret** do **Donate CZ → Nastavení → Platby → PayPal** pro odpovídající režim, nebo je nastavte konstantami `DCZ_PAYPAL_TEST_CLIENT_ID`, `DCZ_PAYPAL_TEST_CLIENT_SECRET`, `DCZ_PAYPAL_LIVE_CLIENT_ID` a `DCZ_PAYPAL_LIVE_CLIENT_SECRET`.
3. U aplikace zapněte funkci **Subscriptions** (pro měsíční dary).

### 2. Webhook

1. V detailu aplikace v sekci **Webhooks** přidejte URL webhooku z **Donate CZ → Nastavení → Platby**, například `https://vas-web.cz/wp-json/donate-cz/v1/webhook/paypal`.
2. Vyberte události `CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DECLINED`, `PAYMENT.CAPTURE.REFUNDED`, `BILLING.SUBSCRIPTION.ACTIVATED`, `BILLING.SUBSCRIPTION.CANCELLED`, `BILLING.SUBSCRIPTION.EXPIRED`, `BILLING.SUBSCRIPTION.SUSPENDED`, `BILLING.SUBSCRIPTION.PAYMENT.FAILED` a `PAYMENT.SALE.COMPLETED`.
3. Zkopírujte **Webhook ID** do pole „Webhook ID“ (nebo konstanty `DCZ_PAYPAL_TEST_WEBHOOK_ID` / `DCZ_PAYPAL_LIVE_WEBHOOK_ID`).

Bez Webhook ID se PayPal nepovažuje za nastavený: každou notifikaci plugin ověřuje dotazem u PayPalu (`verify-webhook-signature`) a k tomu ID webhooku potřebuje.

### 3. Jak to funguje

- Plugin vytvoří objednávku v CZK. Po schválení dárcem ji dokončí ze serveru (z notifikace `CHECKOUT.ORDER.APPROVED`, nebo když se dárce vrátí na web). Z prohlížeče se platba nikdy nedokončuje.
- Pro měsíční dary plugin při prvním použití vytvoří v PayPalu produkt a pro každou částku jeden plán. ID si pamatuje, takže pro stejnou částku se plán znovu nevytváří.
- Měsíční částku přes PayPal plugin zaokrouhlí na celé desítky Kč (polovina nahoru, vždy v mezích kampaně). Formulář dárci zaokrouhlenou částku ukáže předem.
- **Přepsání ceny (zatím vypnuté).** PayPal umožňuje při vytvoření předplatného přepsat cenu plánu. Pak stačí jeden plán pro měnu. Dokumentace ale neříká, jestli se přepsání týká jen daného předplatného. Proto je vypnuté, dokud se to neověří v sandboxu (viz `OPEN-QUESTIONS.md`). Zapíná se v **Nastavení → Platby → Měsíční dary** volbou „PayPal: cena měsíčního daru bez plánu pro každou částku“ (výchozí vypnuto). Když PayPal přepsání odmítne, plugin použije plán pro danou částku.
- Změnu částky musí dárce v PayPalu schválit. Odkaz pro správu proto založí nový měsíční dar s novou částkou a starý zruší, až PayPal zaplatí první platbu nového.
- Každá platba předplatného (`PAYMENT.SALE.COMPLETED`) se zapíše jako dar. První platba zaplatí první dar.
- Neúspěšné platby PayPal opakuje sám. Po počtu neúspěšných pokusů z **Nastavení → Platby → Měsíční dary** (výchozí 3; platí pro plány vytvořené po změně nastavení) předplatné pozastaví a plugin ho zruší.
- Refundace jednorázového daru funguje z detailu daru. Platby měsíčních darů vracejte v účtu PayPal (viz `OPEN-QUESTIONS.md`).

## Add-ony platebních bran

Stripe, PayPal a bankovní převod (QR platba a Fio) jsou součástí Donate CZ. Brány **GoPay, Comgate, ThePay, Pays, GP webpay (i Fio banka) a ČSOB** jsou od verze 1.0.8 samostatné add-ony: každá je vlastní plugin ve vlastním repozitáři na GitHubu (`novlib/donate-cz-gopay`, `-comgate`, `-thepay`, `-pays`, `-gpwebpay`, `-csob`).

- **Instalace:** Nastavení → Platby → **Add-ony** → **Nainstalovat a aktivovat**. Plugin stáhne nejnovější vydání add-onu z GitHubu a před instalací ověří kontrolní součet SHA-256 a podpis Ed25519 stejným klíčem jako aktualizace Donate CZ. Neověřený balíček se nikdy nenainstaluje. Je potřeba oprávnění ke správě nastavení Donate CZ a k instalaci pluginů (`install_plugins`). Na webu s `DISALLOW_FILE_MODS` nebo s FTP údaji pro zápis nahrajte ZIP z GitHubu ručně v Pluginy → Instalace pluginů.
- **Aktualizace:** nainstalované add-ony nabízí WordPress v Nástěnka → Aktualizace jako ostatní pluginy, se stejným ověřením podpisu. Tlačítko **Zkontrolovat nové verze** se zeptá GitHubu hned.
- **Klíče a nastavení** zůstávají v Donate CZ. Deaktivace add-onu nic nemaže a po aktivaci brána funguje se stejnými klíči.
- **Přechod z verze 1.0.7:** aktualizace Donate CZ žádný add-on sama neinstaluje. Pokud má web klíče některé z těchto bran, zobrazí se v administraci červené upozornění s tlačítkem **Nainstalovat a aktivovat**. Dokud add-on není aktivní, dar přes bránu nejde zaplatit a notifikace brány dostávají odpověď **503** (s `Retry-After: 3600`), aby je brána poslala znovu později a žádná platba se neztratila. Proto add-on nainstalujte hned po aktualizaci.
- **Pro vývojáře:** add-on registruje bránu akcí `dcz_gateways` (`$registry`, `$context`). `DonateCZ\Addons\GatewayContext` poskytuje služby jádra (HTTP klient, cache tokenů, čísla objednávek, úložiště klíčů, log, dary, režim, tajné klíče, čas, adresy REST). Verze API je `AddonCatalog::API_VERSION` (nyní 1).

## GoPay

Platba kartou (včetně Apple Pay a Google Pay) a bankovním tlačítkem přes **GoPay REST API**.

### 1. Údaje

1. V obchodním účtu GoPay zjistěte **GoID** (desetimístné číslo e-shopu), **ClientID** a **ClientSecret**. Pro testovací režim použijte údaje ze sandboxu (`gw.sandbox.gopay.com`).
2. Vložte je do **Donate CZ → Nastavení → Platby → GoPay** pro odpovídající režim, nebo je nastavte konstantami `DCZ_GOPAY_TEST_GOID`, `DCZ_GOPAY_TEST_CLIENT_ID`, `DCZ_GOPAY_TEST_CLIENT_SECRET` (a `…_LIVE_…`).
3. V **Nastavení → Platby → Platební metody** přiřaďte bráně GoPay způsoby „Karta“ a „Online bankovní převod“.

Notifikační adresu GoPay není potřeba nikde zadávat: plugin ji posílá s každou platbou.

### 2. Jak to funguje

- GoPay posílá notifikaci jen s ID platby a bez podpisu. Plugin proto na každou notifikaci stav platby ověří dotazem na GoPay a podle odpovědi rozhodne. Platby jiného e-shopu (jiné GoID) odmítne.
- Měsíční dar funguje **jen s kartou**. První platba založí opakování „na vyžádání“ (ON_DEMAND). Další platby strhává plugin sám jednou za hodinu (WP-Cron), vždy v den splatnosti.
- Neúspěšnou platbu plugin zopakuje podle **Nastavení → Platby → Měsíční dary** (výchozí: po 3 dnech, nejvýše 3 pokusy). Pak měsíční dar zruší a v GoPay ukončí opakování. Dárce dostane e-mail po každé neúspěšné platbě.
- Změna částky z odkazu pro správu platí od další platby. GoPay u opakování na vyžádání dovoluje částku měnit u každé platby.
- **Opakované platby musí v ostrém provozu povolit GoPay.** Před spuštěním měsíčních darů napište podpoře GoPay. Dokud nejsou povolené, GoPay další platbu odmítne a plugin dárci i správci pošle e-mail o neúspěšné platbě.
- Refundace (celá i částečná) funguje z detailu daru.

## Comgate

Platba kartou a bankovním tlačítkem přes **Comgate REST API v2.0**. Způsob platby si dárce vybere na stránce Comgate.

### 1. Údaje

1. V klientském portálu Comgate v části **Nastavení obchodů → Propojení obchodu** zjistěte **ID obchodu** (merchant) a **heslo**.
2. Vložte je do **Donate CZ → Nastavení → Platby → Comgate**, nebo je nastavte konstantami `DCZ_COMGATE_TEST_MERCHANT`, `DCZ_COMGATE_TEST_SECRET` (a `…_LIVE_…`). Testovací i ostré platby jdou do stejného obchodu Comgate, testovací s příznakem `test`. Můžete tedy zadat stejné údaje do obou režimů.
3. V portálu Comgate nastavte **URL pro předání výsledku** (push) na `https://vas-web.cz/wp-json/donate-cz/v1/webhook/comgate`. Pokud Comgate u obchodu vyžaduje povolené IP adresy, přidejte IP adresu svého serveru.
4. V **Nastavení → Platby → Platební metody** přiřaďte bráně Comgate způsoby „Karta“ a „Online bankovní převod“.

### 2. Jak to funguje

- Notifikace (push) nese heslo obchodu. Plugin heslo zkontroluje, a pak se na stav platby vždy zeptá Comgate a řídí se jen odpovědí. Platbu druhého režimu (testovací × ostrá) odmítne.
- Číslo objednávky (`refId`) je číselné, nejvýše 10 číslic, jako variabilní symbol.
- Návrat dárce na web stav daru nemění. Když push nedorazí, ověří stav úloha „Kontrola nedokončených plateb“ (každých 5–15 minut).
- **Měsíční dar:** první platba se založí jako iniciační (`initRecurring`). Další platby strhává plugin jednou za hodinu (WP-Cron) přes `recurring.json`, nejméně 10 Kč. Opakované platby musí pro obchod povolit Comgate. Comgate nemá sérii plateb, kterou by bylo třeba rušit: po zrušení měsíčního daru plugin prostě další platbu nestrhne.
- Refundace (celá i částečná) funguje z detailu daru.

## Pays

Platba kartou a bankovním převodem přes **Pays** (pays.cz). Způsob platby si dárce vybere na stránce Pays.

### 1. Údaje

1. Po podpisu smlouvy dostanete **ID obchodníka** (Merchant) a **ID obchodu** (Shop). **Heslo pro API** najdete v administraci Pays v **Nastavení → Komunikační adresy**.
2. Vložte je do **Donate CZ → Nastavení → Platby → Pays**, nebo je nastavte konstantami `DCZ_PAYS_TEST_MERCHANT`, `DCZ_PAYS_TEST_SHOP`, `DCZ_PAYS_TEST_API_PASSWORD` (a `…_LIVE_…`).
3. Pays vyžaduje, abyste jejím administrátorům poslali tři **komunikační adresy**. Plugin je zobrazuje na stránce brány (tlačítko Kopírovat):
   - úspěšná platba a chybná platba: `https://vas-web.cz/wp-json/donate-cz/v1/return/pays`;
   - potvrzení na pozadí: `https://vas-web.cz/wp-json/donate-cz/v1/webhook/pays`.
4. Pays nemá samostatné testovací prostředí. Pro testovací režim použijte svůj obchod s testovací platební metodou, kterou Pays zpřístupní po registraci.

### 2. Jak to funguje

- Jediný důvěryhodný zdroj je **potvrzení na pozadí**, podepsané HMAC-MD5 heslem pro API. Plugin podpis ověří, zkontroluje částku a měnu a odpoví HTTP 200 (Pays bere 202 i 200). Návrat dárce na web je jen informativní.
- Pays nemá API pro dotaz na stav ani pro refundace. **Platbu vracejte v administraci Pays.** Plugin to správci při pokusu o refundaci oznámí.
- Stav 1 („čeká se na potvrzení offline platby“) ponechá dar čekající. Dar, který se do nastavené doby (výchozí 24 h) nezaplatí, se označí jako opuštěný; pozdější potvrzení se přesto zapíše jako zaplacení.
- **Měsíční dar** funguje v režimu připomínky (viz níže): Pays opakované platby nenabízí.

## GP webpay a Fio banka

Platba kartou přes **GP webpay** (Global Payments Europe). Stejnou bránu používají Komerční banka, ČSOB, Fio banka a další banky. Fio banka má v pluginu samostatnou položku „Fio banka (GP webpay)“ s vlastními údaji, ostatní banky používají položku „GP webpay“.

### 1. Údaje a klíče

1. Od banky dostanete **číslo obchodníka** (10 číslic) a přístup do portálu GP webpay. **ID poskytovatele** (4 číslice, např. `0100` Komerční banka, `0300` ČSOB, `0880` Global Payments) vám sdělí banka.
2. V portálu GP webpay vygenerujte **soukromý klíč** a nahrajte do portálu odpovídající veřejný klíč. Soukromý klíč vložte do **Donate CZ → Nastavení → Platby** (uloží se šifrovaně a stránka ukazuje jen otisk), nebo uložte soubor mimo webový adresář a cestu nastavte konstantou, např. `define( 'DCZ_GPWEBPAY_LIVE_PRIVATE_KEY_FILE', '/home/web/keys/gpwebpay.pem' );`. Heslo ke klíči vložte do pole „Heslo k soukromému klíči“.
3. Z portálu stáhněte **veřejný klíč GPE** (`gpe.signing_test.cer` / `gpe.signing_prod.cer`) a vložte ho ve formátu PEM (text začínající `-----BEGIN CERTIFICATE-----`). Binární soubor `.cer` převeďte příkazem `openssl x509 -inform der -in gpe.signing_prod.cer -out gpe.pem`.
4. Návratová adresa je `https://vas-web.cz/wp-json/donate-cz/v1/return/gpwebpay` (u Fio `…/return/fio`). Plugin ji posílá s každou platbou, v portálu ji nastavovat nemusíte.

### 2. Jak to funguje

- Dárce zaplatí na stránce GP webpay a vrátí se na web. Návrat s platným podpisem GPE jen určí dar; stav plugin vždy ověří dotazem `getPaymentStatus` (WS API) a řídí se jen podepsanou odpovědí. GP webpay neposílá notifikace na pozadí. Když dárce stránku zavře, stav ověří úloha „Kontrola nedokončených plateb“.
- Číslo objednávky je číselné a slouží i jako variabilní symbol.
- Refundace (celá i částečná) funguje z detailu daru přes `processRefund`.
- **Měsíční dar** funguje v režimu připomínky (viz níže).

## ČSOB

Platba kartou přes **platební bránu ČSOB** (eAPI 1.9).

### 1. Údaje a klíče

1. V obchodnickém portálu ČSOB (generátor klíčů) zjistěte **Merchant ID** a vygenerujte **soukromý klíč**. Veřejný klíč nahrajte do portálu.
2. Merchant ID a soukromý klíč vložte do **Donate CZ → Nastavení → Platby → ČSOB** (klíč se uloží šifrovaně, stránka ukazuje jen otisk), nebo nastavte konstanty `DCZ_CSOB_TEST_MERCHANT_ID` a `DCZ_CSOB_TEST_PRIVATE_KEY_FILE` (a `…_LIVE_…`).
3. Veřejné klíče ČSOB (testovací i ostrý) jsou součástí pluginu, stažené z oficiálního repozitáře `github.com/csob/paymentgateway`.

### 2. Jak to funguje

- Plugin založí platbu (`payment/init`) a pošle dárce na stránku ČSOB. Návrat s platným podpisem ČSOB jen určí dar; stav plugin vždy ověří dotazem `payment/status`. ČSOB neposílá notifikace na pozadí, nedokončené platby ověřuje úloha „Kontrola nedokončených plateb“.
- Refundace: platbu, kterou ČSOB ještě nezúčtovala (obvykle do konce dne), lze jen celou stornovat. Po zúčtování funguje celá i částečná refundace.
- **Měsíční dar (OneClick)** je připravený, ale ve výchozím stavu vypnutý, dokud se neověří v testovacím prostředí ČSOB. Zapíná se v **Nastavení → Platby → Měsíční dary → ČSOB: měsíční dary (OneClick)**. Pak první platba uloží šablonu OneClick a další platby strhává plugin. OneClick musí pro obchod povolit ČSOB.

## ThePay

Platba kartou a online bankovním převodem přes **ThePay** (REST API). Plugin je napsaný podle oficiální specifikace OpenAPI (`docs/vendor/thepay/openapi.yaml`), ne podle SDK.

### 1. Údaje

1. Založte si účet v **demo administraci** (`https://demo.admin.thepay.eu/`) a pro ostrý provoz v administraci `https://admin.thepay.eu/`.
2. V sekci **Implementace** najdete **Merchant ID**, **ID projektu** a **heslo pro API**. Vložte je do **Donate CZ → Nastavení → Platby → ThePay** (testovací režim pluginu = demo ThePay), nebo je nastavte konstantami `DCZ_THEPAY_TEST_MERCHANT_ID`, `DCZ_THEPAY_TEST_PROJECT_ID`, `DCZ_THEPAY_TEST_PASSWORD` (a `…_LIVE_…`).
3. **Povolte IP adresu serveru.** ThePay přijímá volání API jen z povolených IP adres (sekce **Implementace**). Bez toho každé volání skončí chybou 403. Hvězdičku (`*`, povolení odkudkoli) používejte jen v demu.
4. **Přesné hodiny serveru.** Každý požadavek je podepsaný aktuálním časem (`SignatureDate`) a ThePay ho přijme jen s odchylkou nejvýše 20 sekund. Server musí mít čas synchronizovaný přes NTP. Jinak ThePay odpovídá chybou 401 (neplatný podpis).
5. V **Nastavení → Platby → Platební metody** přiřaďte bráně ThePay způsoby „Karta“ a „Online bankovní převod“.

### 2. Jak to funguje

- ID platby u ThePay (`uid`) je veřejné ID daru. Opakované založení stejné platby vrátí tutéž platbu.
- **Platební metody** plugin načítá z ThePay (`/methods`, mezipaměť 12 hodin) a podle jejich štítků je řadí do skupin: karta (`card`) a online bankovní převod (`bank_transfer` + `online`). Dárce na stránce ThePay může metodu změnit.
- **Notifikace** posílá ThePay jako GET na `https://vas-web.cz/wp-json/donate-cz/v1/webhook/thepay` (plugin adresu posílá s každou platbou, v administraci ji nastavovat nemusíte). Notifikace nic nedokazuje: plugin zkontroluje ID projektu a stav platby si vždy načte z ThePay. Návrat dárce na web stav nemění. Když notifikace nedorazí, ověří stav úloha „Kontrola nedokončených plateb“.
- **Refundace** (celá i částečná) z detailu daru. Plugin se nejdřív zeptá, kolik lze vrátit. Když metoda automatické vracení nepodporuje, vraťte peníze v administraci ThePay.
- **Měsíční dar:** první platba založí pravidelné předplatné (`subscription.type = regular`, nejkratší interval 28 dní) jen s metodou, která má štítek `recurring_payments`. Další platby strhává plugin přes endpoint v2. Výsledek přijde notifikací (odpověď 202 = čeká na potvrzení banky). Když ThePay oznámí, že další platby už nejsou možné (`recurring_payments_available = false`), plugin měsíční dar ukončí. Částku pravidelného předplatného nelze změnit: změna částky založí nový měsíční dar, který starý nahradí.
- Když ThePay u některého endpointu pošle hlavičku `Deprecated`, plugin to zapíše do logu (**Nástroje → Log**) jako varování. Znamená to, že plugin bude potřebovat aktualizaci.
- ThePay při údržbě odpovídá 503. Platbu pak nelze založit a dárce dostane obecnou chybu.

## Bankovní převod a QR platba

Způsob platby **Bankovní převod** nepotřebuje žádnou bránu (zadání kap. 7.10):

1. V **Nastavení → Platby → Bankovní převod a párování** vyplňte číslo účtu (`předčíslí-číslo/kód banky` nebo IBAN), název banky a zprávu pro příjemce (nejvýše 60 znaků, značky `{campaign}` a `{vs}`). Neplatné číslo účtu (kontrola modulo 11, u IBAN modulo 97) se neuloží. Kampaň může mít vlastní účet (**Bankovní účet pro tuto kampaň**); neplatný účet kampaně se ignoruje a použije se účet webu.
2. V **Nastavení → Platby → Platební metody** zapněte „Bankovní převod“ a vyberte bránu „Bankovní převod“.

Jak to funguje:

- Po odeslání formuláře vznikne dar ve stavu **čeká na převod** s vlastním náhodným variabilním symbolem (výchozí 10 číslic, nikdy nezačíná nulou, kontroluje se proti darům i měsíčním darům). Dárce hned uvidí číslo účtu, IBAN, VS, částku, zprávu a QR platbu a stejné údaje dostane e-mailem. QR kód je v e-mailu jako příloha `qr-platba.png` (e-mailové programy nezobrazují SVG).
- E-mail s údaji k převodu se posílá před zaplacením, proto obsahuje jen pevné texty a platební údaje, nikdy jméno ani vzkaz dárce. Platí limity formuláře na e-mail a IP adresu.
- **Měsíční dar převodem** je trvalý příkaz: dárce dostane instrukce s **stálým VS měsíčního daru** a příkaz si nastaví ve své bance. Zrušit nebo změnit ho může jen dárce v bance.
- Po 7 dnech bez platby dostane dárce jednu připomínku (0 = vypnuto), po 14 dnech se dar označí jako nedokončený. Obě lhůty nastavíte. Převod, který dorazí později, se přesto spáruje.
- Dar zaplatí jen spárovaný bankovní pohyb (od další části milníku M6) nebo správce tlačítkem **Označit jako zaplacený** v detailu daru (oprávnění `dcz_manage_donations`, potvrzení a záznam v auditním logu). Návrat dárce ani žádná adresa na webu stav nemění.
- Vrácení převodu proveďte převodem ze své banky.

### Automatické párování přes API Fio banky

1. V internetovém bankovnictví Fio otevřete **Nastavení → API** a vytvořte token **jen pro čtení** pro účet, na který chodí dary. Token se musí silně autorizovat a použít jde až **5 minut** po autorizaci. Platí nejvýše **180 dní**.
2. V **Donate CZ → Bankovní převody** token vložte a zadejte datum konce jeho platnosti. Token se uloží šifrovaně a už se nezobrazí (jen poslední 4 znaky). Místo toho ho lze nastavit konstantou `DCZ_FIO_TOKEN` ve `wp-config.php`.
3. Plugin stahuje nové pohyby každých 15 minut (**Nastavení → Platby → Bankovní převod a párování → Stahovat bankovní pohyby každých**, 15 až 1440 minut). Tlačítko **Stáhnout teď** stáhne pohyby hned.

Jak párování funguje:

- Ukládají se jen **příchozí** pohyby. Stejný pohyb (stejné ID pohybu Fio) se nikdy nezpracuje dvakrát.
- Pohyb se spáruje jen podle **variabilního symbolu a přesné částky** (a měny), nikdy podle jména plátce. Úvodní nuly ve VS nevadí.
- **Spárováno:** dar se označí jako zaplacený a proběhne vše jako po platbě kartou (e-mail dárci, součty kampaně, u trvalého příkazu aktivace měsíčního daru). Pozdní převod zaplatí i nedokončený dar.
- **Jiná částka:** VS souhlasí, částka ne. Dar se nezaplatí, dokud ji správce neuzná. Správce dostane e-mail.
- **Nespárováno:** bez VS, neznámý VS, dar už zaplacený nebo zrušený.
- Seznam pohybů ukazuje účet plátce zkráceně (např. `…3333/2010`).

### Import výpisu (ostatní banky)

V **Donate CZ → Bankovní převody → Import bankovního výpisu** nahrajete výpis z internetového bankovnictví:

- **GPC (ABO):** podle popisu Fio „Struktura GPC formátu“. Berou se jen kreditní položky (kód účtování 2), storna řeší správce ručně.
- **camt.053 (XML):** libovolná verze 001.xx. Soubor s deklarací typu dokumentu (`<!DOCTYPE`) se odmítne (ochrana proti XXE). VS, SS a KS se čtou z `EndToEndId` ve tvaru `/VS…/SS…/KS…` nebo ze strukturované reference (bod 96 v OPEN-QUESTIONS).
- **CSV:** nastavíte oddělovač, kódování (UTF-8 nebo Windows-1250), počet řádků hlavičky a čísla sloupců. Povinné jsou datum a částka. Nastavení se zapamatuje. Záporné částky (odchozí platby) se přeskočí, nečitelné řádky se spočítají.

Soubor se přečte v paměti a nikam se neukládá (nejvýše 5 MB, 20 000 pohybů). Stejný výpis lze importovat opakovaně: pohyb s ID od banky se pozná podle ID, jinak podle otisku z data, částky, měny, VS, účtu plátce a zprávy. Dvě stejné platby v jednom souboru se rozliší pořadím. Stejná platba stažená z API i importovaná ze souboru se uloží dvakrát, ale podruhé se nezaplatí (dar je už zaplacený).

### Ruční řešení pohybů

U nespárovaných pohybů a pohybů s jinou částkou je v seznamu **Vyřešit**:

- **Uznat tuto částku:** zaplatí dar (nebo splátku trvalého příkazu) s částkou, která přišla. U jednorázového daru se změní jeho částka a uhrazený poplatek se zruší.
- **Přiřadit:** k číslu daru nebo k ID daru či měsíčního daru. Lze jen dar bankovním převodem, který na peníze čeká (i nedokončený), nebo trvalý příkaz. Jinou částku je třeba výslovně uznat.
- **Vytvořit zaplacený dar** ve zvolené kampani. Jméno plátce z výpisu je předvyplněné. Se zadaným e-mailem dostane dárce obvyklé poděkování. Bez e-mailu lze dárce (e-mail a adresu) doplnit později u daru (**Doplnit dárce**), například kvůli potvrzení o daru.
- **Není to dar (ignorovat).**

Každá akce se zapíše do auditního logu a pohyb jde vyřešit jen jednou. Jméno, účet a zprávu plátce plugin po **Nastavení → Bezpečnost → Soukromí a data → Uchovávat údaje plátců u bankovních pohybů** (výchozí 365 dní) smaže. Datum, částka, symboly a spárovaný dar zůstanou.

### Měsíční dar trvalým příkazem

- První platba aktivuje měsíční dar a každá další je nová splátka. Každá platba posune příští splatnost o měsíc, i když jich výpis přinese víc najednou.
- Jiná částka čeká na uznání správcem. Měsíční částka se uznáním nemění.
- **7 dní po splatnosti** bez platby je měsíční dar po splatnosti. Dárce dostane e-mail s údaji trvalého příkazu, správce také.
- **Po druhé vynechané platbě** se měsíční dar zruší. E-mail dárci připomene, že trvalý příkaz musí zrušit ve své bance, a obsahuje odkaz na obnovení.
- Platba, která dorazí později, měsíční dar znovu aktivuje. Platba ke zrušenému měsíčnímu daru se zaznamená jako dar k němu, měsíční dar zůstane zrušený a správce dostane e-mail.

Limity Fio:

- Fio povoluje **jeden dotaz za 30 sekund na token** (jinak odpoví HTTP 409). Plugin si čas každého dotazu pamatuje a druhý dotaz dřív vůbec nepošle. Tlačítko **Stáhnout teď** je mezitím neaktivní a při příliš častém kliknutí se zobrazí, za kolik sekund to jde znovu. Stahování z cronu a z tlačítka se navzájem vylučuje.
- Fio si samo posouvá zarážku posledního stažení. Když se pohyby nepodaří uložit, plugin zarážku při dalším běhu vrátí (`set-last-id`) a pohyby stáhne znovu. Nic se neztratí.
- HTTP 500 znamená neexistující nebo neaktivní token: v administraci se objeví trvalé upozornění.
- Upozornění na konec platnosti tokenu: e-mail správci **14 dní** a znovu **3 dny** předem a po vypršení. V administraci je od 14 dní předem trvalé upozornění. Platnost prodloužíte v bankovnictví Fio. Po uložení nového tokenu zadejte i nové datum.

## Měsíční dary placené ručně (režim připomínky)

Brány bez automatických opakovaných plateb (Pays, GP webpay, Fio) nabízejí měsíční dar v **režimu připomínky** (zadání kap. 8.3):

- Formulář u takové platební metody dárci předem napíše, že se platba nestrhává automaticky.
- Několik dní před každým termínem (**Nastavení → Platby → Měsíční dary → Připomínka: dní před termínem platby**, výchozí 3) plugin připraví čekající platbu a pošle dárci e-mail s odkazem k zaplacení. Odkaz je podepsaný, platí přibližně 40 dní a vede jen na platbu této jedné splátky. Šablonu e-mailu nelze vypnout.
- Splátka, která není zaplacená, když přijde čas připomínky za další měsíc, se počítá jako zmeškaná. Po nastaveném počtu zmeškaných měsíců za sebou (výchozí 2) měsíční dar skončí a dárce dostane e-mail o zrušení.
- Připomínky rozesílá hodinová úloha WP-Cron (stejná jako u měsíčních plateb GoPay a Comgate).

## Měsíční dary a dárcovský portál

- Měsíční dar nabízí formulář jen tehdy, když je pro daný způsob platby nastavená brána s opakovanými platbami (Stripe, PayPal, GoPay s kartou) a v **Nastavení → Platby → Platební metody** je u něj povolený měsíční dar.
- Přehled měsíčních darů a jejich zrušení najdete v **Donate CZ → Měsíční dary**.
- **Dárcovský portál:** vytvořte stránku se shortcodem `[donate_portal]` a vyberte ji v **Nastavení → Obecné → Organizace → Stránka dárcovského portálu**. Dárce zadá e-mail a dostane jednorázový přihlašovací odkaz (platí 30 minut). V portálu vidí své dary a měsíční dary a může je zrušit.
- **Odkaz pro správu** v e-mailech k měsíčnímu daru platí 30 dní a každý e-mail nese nový. Otevře stránku jen pro jeden měsíční dar, bez osobních údajů. Dárce tam může měsíční dar zrušit, změnit částku a po neúspěšné platbě zaplatit jinou kartou. Zrušený dar může obnovit. Ostatní dary a osobní údaje se zobrazí až po přihlášení jednorázovým odkazem.
- „Zaplatit jinou kartou“ a „Obnovit“ založí nový měsíční dar se stejnou kampaní a stejným způsobem platby a pošlou dárce na platební stránku brány. Původní měsíční dar se zruší až po zaplacení nového. Když dárce platbu nedokončí, nic se nemění. Když na tlačítko klikne znovu do hodiny se stejnou částkou, dostane stejnou rozpracovanou platební stránku. Pokud přesto zaplatí dva nové měsíční dary, plugin druhý sám zruší a pošle správci e-mail (první platbu druhého daru může správce vrátit).
- Když brána odmítne zrušit nahrazený měsíční dar, plugin to zkusí znovu po 1, 3 a 6 hodinách. Pokud se to nepodaří, pošle správci e-mail, v administraci zobrazí upozornění a dar v **Měsíční dary** označí „Vyžaduje zásah“. Zrušte ho pak v administraci brány a potom v pluginu. Měsíční dary GoPay strhává plugin, proto je zruší rovnou a další platbu už nestrhne.
- Počet pokusů a rozestup opakování nastavíte v **Nastavení → Platby → Měsíční dary**.
- Stránku portálu vyřaďte z cache stránek. Plugin to stránce sám nastaví (hlavičky `no-cache` a konstanta `DONOTCACHEPAGE`), ale některé CDN je ignorují.
- Na webu musí běžet WP-Cron, ideálně spouštěný systémovým cronem (viz níže). Bez něj se nestrhávají měsíční platby GoPay. **Donate CZ → Nástroje → Stav systému** upozorní, když se hodinová úloha zpožďuje o více než 2 hodiny.

## Systémový cron

WP-Cron se spouští jen při návštěvě webu. Na webu s malou návštěvností se proto měsíční platby GoPay mohou strhnout pozdě. Spolehlivější je systémový cron:

1. Do `wp-config.php` přidejte `define( 'DISABLE_WP_CRON', true );`.
2. Na serveru nastavte úlohu, která se spustí každých 5–15 minut. Vyberte jednu z možností:
   - s WP-CLI (doporučeno): `*/5 * * * * cd /cesta/k/webu && wp cron event run --due-now --quiet`
   - bez WP-CLI: `*/5 * * * * curl -fsS -o /dev/null https://vas-web.cz/wp-cron.php?doing_wp_cron`
3. Na hostingu bez přístupu k crontabu použijte plánovač úloh v administraci hostingu (většina českých hostingů ho má) nebo externí službu, která adresu `https://vas-web.cz/wp-cron.php?doing_wp_cron` volá každých 5–15 minut.
4. Po hodině zkontrolujte **Donate CZ → Nástroje → Stav systému**: řádky „Úloha měsíčních plateb“ a „Kontrola nedokončených plateb“ mají být v pořádku a ukazovat čas posledního běhu.

Úloha **Kontrola nedokončených plateb** běží každých 5–15 minut (**Nastavení → Platby → Platební metody**). U plateb starších 5 minut a mladších 48 hodin se zeptá brány na stav. Pro GP webpay a ČSOB je nezbytná, protože tyto brány výsledek jinak hlásí jen přes prohlížeč dárce. Dary, které se do nastavené doby (výchozí 24 h) nezaplatí, označí jako opuštěné.
