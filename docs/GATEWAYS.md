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

### Řešení potíží

- **Dar zůstává ve stavu „čeká na platbu“:** zkontrolujte v administraci Stripe u webhooku, jestli se notifikace doručují (odpověď 200). Odpověď 400 znamená špatný podpisový klíč (nebo klíč jiného režimu). Podrobnosti najdete v **Donate CZ → Nástroje → Log**.
- **„Online dary teď nejsou k dispozici“:** brána není nastavená pro aktuální režim, nebo jí není přiřazený žádný způsob platby.
- **E-maily nechodí:** použijte SMTP plugin a v **Donate CZ → E-maily** si pošlete testovací e-mail.
