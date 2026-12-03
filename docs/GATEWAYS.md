# Platební brány

Návod na nastavení platebních bran v pluginu Donate CZ. Tajné údaje (klíče) se zadávají v administraci **Donate CZ → Platební brány** nebo jako konstanty ve `wp-config.php` (konstanta má přednost). V databázi se ukládají šifrovaně a v administraci se zobrazují jen maskované.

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

Klíč testovacího režimu nikdy nefunguje v ostrém režimu a naopak. Režim se přepíná v **Donate CZ → Nastavení → Platební režim**.

### 2. Webhook

Stav daru se mění jen podle ověřené notifikace (webhooku) od Stripe, nikdy podle návratu dárce na web.

1. V administraci **Donate CZ → Platební brány** zkopírujte **URL webhooku**, například `https://vas-web.cz/wp-json/donate-cz/v1/webhook/stripe`.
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

Jakmile jsou klíč i podpisový klíč vyplněné, u brány se zobrazí stav „Připraveno“. Pak lze v **Nastavení → Způsoby platby** přiřadit způsob „Karta“ bráně Stripe.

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
- Neúspěšnou platbu (`invoice.payment_failed`) Stripe opakuje podle nastavení **Billing → Revenue recovery → Retries** (Smart Retries). Plugin předplatné označí „po splatnosti“ a jednou pošle dárci i správci e-mail. Vlastní opakování nepřidává.
- Když Stripe po vyčerpání pokusů předplatné zruší (`customer.subscription.deleted`), zruší se i v pluginu. V nastavení Retries doporučujeme na konci zvolit **zrušit předplatné**.
- Zrušení z pluginu (dárce v portálu, správce v **Donate CZ → Měsíční dary**) předplatné zruší i ve Stripe.
- Refundace platby měsíčního daru funguje stejně jako u jednorázového daru.

### Řešení potíží

- **Dar zůstává ve stavu „čeká na platbu“:** zkontrolujte v administraci Stripe u webhooku, jestli se notifikace doručují (odpověď 200). Odpověď 400 znamená špatný podpisový klíč (nebo klíč jiného režimu). Podrobnosti najdete v **Donate CZ → Nástroje → Log**.
- **„Online dary teď nejsou k dispozici“:** brána není nastavená pro aktuální režim, nebo jí není přiřazený žádný způsob platby.
- **E-maily nechodí:** použijte SMTP plugin a v **Donate CZ → E-maily** si pošlete testovací e-mail.

## PayPal

Jednorázový dar se platí přes **PayPal Orders v2**: dárce dar schválí na stránce PayPal a plugin platbu dokončí (capture) na serveru. Měsíční dar používá **PayPal Subscriptions** a PayPal pak strhává platby sám.

### 1. Aplikace a klíče

1. Přihlaste se na [developer.paypal.com](https://developer.paypal.com) a v **Apps & Credentials** vytvořte aplikaci typu „Merchant“. Testovací (Sandbox) a ostrý (Live) režim mají samostatné aplikace.
2. Zkopírujte **Client ID** a **Secret** do **Donate CZ → Platební brány → PayPal** pro odpovídající režim, nebo je nastavte konstantami `DCZ_PAYPAL_TEST_CLIENT_ID`, `DCZ_PAYPAL_TEST_CLIENT_SECRET`, `DCZ_PAYPAL_LIVE_CLIENT_ID` a `DCZ_PAYPAL_LIVE_CLIENT_SECRET`.
3. U aplikace zapněte funkci **Subscriptions** (pro měsíční dary).

### 2. Webhook

1. V detailu aplikace v sekci **Webhooks** přidejte URL webhooku z **Donate CZ → Platební brány**, například `https://vas-web.cz/wp-json/donate-cz/v1/webhook/paypal`.
2. Vyberte události `CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DECLINED`, `PAYMENT.CAPTURE.REFUNDED`, `BILLING.SUBSCRIPTION.ACTIVATED`, `BILLING.SUBSCRIPTION.CANCELLED`, `BILLING.SUBSCRIPTION.EXPIRED`, `BILLING.SUBSCRIPTION.SUSPENDED`, `BILLING.SUBSCRIPTION.PAYMENT.FAILED` a `PAYMENT.SALE.COMPLETED`.
3. Zkopírujte **Webhook ID** do pole „Webhook ID“ (nebo konstanty `DCZ_PAYPAL_TEST_WEBHOOK_ID` / `DCZ_PAYPAL_LIVE_WEBHOOK_ID`).

Bez Webhook ID se PayPal nepovažuje za nastavený: každou notifikaci plugin ověřuje dotazem u PayPalu (`verify-webhook-signature`) a k tomu ID webhooku potřebuje.

### 3. Jak to funguje

- Plugin vytvoří objednávku v CZK. Po schválení dárcem ji dokončí ze serveru (z notifikace `CHECKOUT.ORDER.APPROVED`, nebo když se dárce vrátí na web). Z prohlížeče se platba nikdy nedokončuje.
- Pro měsíční dary plugin při prvním použití vytvoří v PayPalu produkt a pro každou částku jeden plán. ID si pamatuje, takže pro stejnou částku se plán znovu nevytváří.
- Každá platba předplatného (`PAYMENT.SALE.COMPLETED`) se zapíše jako dar. První platba zaplatí první dar.
- Neúspěšné platby PayPal opakuje sám. Po třech neúspěšných pokusech předplatné pozastaví a plugin ho zruší.
- Refundace jednorázového daru funguje z detailu daru. Platby měsíčních darů vracejte v účtu PayPal (viz `OPEN-QUESTIONS.md`).

## GoPay

Platba kartou (včetně Apple Pay a Google Pay) a bankovním tlačítkem přes **GoPay REST API**.

### 1. Údaje

1. V obchodním účtu GoPay zjistěte **GoID** (desetimístné číslo e-shopu), **ClientID** a **ClientSecret**. Pro testovací režim použijte údaje ze sandboxu (`gw.sandbox.gopay.com`).
2. Vložte je do **Donate CZ → Platební brány → GoPay** pro odpovídající režim, nebo je nastavte konstantami `DCZ_GOPAY_TEST_GOID`, `DCZ_GOPAY_TEST_CLIENT_ID`, `DCZ_GOPAY_TEST_CLIENT_SECRET` (a `…_LIVE_…`).
3. V **Nastavení → Způsoby platby** přiřaďte bráně GoPay způsoby „Karta“ a „Online bankovní převod“.

Notifikační adresu GoPay není potřeba nikde zadávat: plugin ji posílá s každou platbou.

### 2. Jak to funguje

- GoPay posílá notifikaci jen s ID platby a bez podpisu. Plugin proto na každou notifikaci stav platby ověří dotazem na GoPay a podle odpovědi rozhodne. Platby jiného e-shopu (jiné GoID) odmítne.
- Měsíční dar funguje **jen s kartou**. První platba založí opakování „na vyžádání“ (ON_DEMAND). Další platby strhává plugin sám jednou za hodinu (WP-Cron), vždy v den splatnosti.
- Neúspěšnou platbu plugin zopakuje po 3 dnech, nejvýše třikrát. Pak měsíční dar zruší a v GoPay ukončí opakování.
- **Opakované platby musí v ostrém provozu povolit GoPay.** Před spuštěním měsíčních darů napište podpoře GoPay. Dokud nejsou povolené, GoPay další platbu odmítne a plugin dárci i správci pošle e-mail o neúspěšné platbě.
- Refundace (celá i částečná) funguje z detailu daru.

## Měsíční dary a dárcovský portál

- Měsíční dar nabízí formulář jen tehdy, když je pro daný způsob platby nastavená brána s opakovanými platbami (Stripe, PayPal, GoPay s kartou) a v **Nastavení → Způsoby platby** je u něj povolený měsíční dar.
- Přehled měsíčních darů a jejich zrušení najdete v **Donate CZ → Měsíční dary**.
- **Dárcovský portál:** vytvořte stránku se shortcodem `[donate_portal]` a vyberte ji v **Nastavení → Stránka dárcovského portálu**. Dárce zadá e-mail a dostane jednorázový přihlašovací odkaz (platí 30 minut). V portálu vidí své dary a měsíční dary a může je zrušit. E-maily k měsíčnímu daru obsahují odkaz přímo do portálu (platí 30 dní).
- Stránku portálu vyřaďte z cache stránek. Plugin to stránce sám nastaví (hlavičky `no-cache` a konstanta `DONOTCACHEPAGE`), ale některé CDN je ignorují.
- Na webu musí běžet WP-Cron, ideálně spouštěný systémovým cronem. Bez něj se nestrhávají měsíční platby GoPay.
