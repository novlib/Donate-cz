=== Donate CZ ===
Contributors: novlib
Tags: donations, dary, fundraising, czech, qr platba
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.0.8
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Jednorázové i měsíční dary pro české weby: české platební brány, QR platba, variabilní symbol a potvrzení o daru.

== Description ==

Donate CZ je plugin pro sběr jednorázových i měsíčních darů přizpůsobený českému prostředí. Formulář se do webu vkládá shortcodem nebo blokem, takže funguje v libovolném page builderu (Divi, Bricks, Elementor, Gutenberg a další).

Hlavní funkce:

* Jednorázové a měsíční dary v CZK, kampaně s cílem, ukazatelem plnění a seznamem dárců.
* Platební brány Stripe a PayPal, bankovní převod s QR platbou a variabilním symbolem, párování plateb z výpisu (Fio API nebo import souboru). Brány GoPay, Comgate, ThePay, Pays, ČSOB a GP webpay jsou samostatné add-ony, které se instalují v Nastavení → Platby → Add-ony.
* Potvrzení o daru pro daňové účely (PDF), jednotlivě i souhrnně za rok.
* Portál dárce: přehled darů, potvrzení a správa měsíčních darů po přihlášení odkazem nebo kódem z e-mailu.
* Upravitelné e-maily s vlastním vzhledem, předvolby vzhledu formuláře s živým náhledem.
* Přehledy, export CSV, evidence dárců s ochranou osobních údajů (export a výmaz podle GDPR, lhůty uchování).
* Vícejazyčné weby s Polylangem nebo WPML; e-maily chodí dárci v jeho jazyce.
* Žádné CDN, cizí písma ani měřicí skripty; skripty a styly se načítají jen na stránkách s formulářem.

Plugin je ve vývoji. Aktualizace se distribuují přes GitHub Releases: https://github.com/novlib/Donate-cz/releases

Shortcody: `[donate_form]`, `[donate_button]`, `[donate_progress]`, `[donate_campaign]`, `[donate_campaigns]`, `[donate_donors]`, `[donate_stats]`, `[donate_share]`, `[donate_thankyou]` a `[donate_portal]`. Atributy popisuje soubor docs/HOOKS.md v repozitáři.

== Installation ==

1. Stáhněte ZIP z GitHub Releases.
2. V administraci WordPressu otevřete Pluginy → Instalace pluginů → Nahrát plugin.
3. Nahrajte ZIP a plugin aktivujte.
4. Klikněte na „Vytvořit stránky“ v upozornění: vznikne stránka poděkování a stránka portálu dárce.
5. V Donate CZ → Nastavení vyplňte údaje organizace, v Donate CZ → Platební brány nastavte bránu (postup pro každou bránu je v docs/GATEWAYS.md) a založte kampaň.
6. Formulář kampaně upravte v editoru kampaně (bloky, návod v docs/FORMS.md) a vložte ho shortcodem `[donate_cz_form id="…"]` z editoru kampaně nebo blokem „Darovací formulář“.

== Frequently Asked Questions ==

= Funguje plugin s mým page builderem? =

Ano. Shortcode jde vložit do modulu Shortcode, Text nebo Kód v každém builderu. Formulář se sám spustí i ve vyskakovacích oknech a záložkách. Postup ruční kontroly je v docs/BUILDER-CHECKLIST.md.

= Mění stav daru návrat dárce z platební brány? =

Ne. Stav daru se mění jen podle ověřené notifikace brány, dotazu na bránu, spárované bankovní platby nebo ručního zásahu správce.

= Jde plugin použít na síti webů (multisite)? =

Ano. Každý web sítě má vlastní tabulky a nastavení. Síťová správa za všechny weby není součástí pluginu.

== External services ==

Plugin se připojuje k externím službám jen tehdy, když je správce nastaví:

* Platební brány (Stripe, PayPal a brány z add-onů: GoPay, Comgate, ThePay, Pays, ČSOB, GP webpay): při platbě se bráně předá částka, číslo daru a údaje potřebné k platbě; brána posílá zpět notifikace o stavu platby. Platí podmínky a zásady ochrany osobních údajů zvolené brány.
* Fio banka (API): stahování pohybů na účtu kvůli párování převodů, jen se zadaným tokenem.
* ARES (https://ares.gov.cz, Ministerstvo financí ČR): po zapnutí v nastavení se při zadání IČO odešle ze serveru jen toto IČO, aby se doplnil název firmy a adresa.
* Cloudflare Turnstile (https://www.cloudflare.com/products/turnstile/): jen pokud správce vyplní klíče v Donate CZ → Ochrana plateb. Ověřovací skript z challenges.cloudflare.com se dárci načte, až když aktivita vypadá jako card testing; server pak Cloudflaru pošle jen token z ověření (IP adresu dárce neposílá). Platí zásady ochrany osobních údajů Cloudflare.
* GitHub (https://github.com): kontrola nových verzí pluginu (nejvýše jednou za 12 hodin) a stažení aktualizace z GitHub Releases přes api.github.com a release-assets.githubusercontent.com. Před instalací se ověří kontrolní součet SHA-256 a podpis Ed25519. Neposílají se žádné údaje o webu ani o dárcích. Vypnout jde v Nastavení → Obecné → Pokročilé nebo konstantou `DCZ_DISABLE_UPDATER`.

== Privacy ==

Plugin ukládá údaje dárců do vlastních tabulek v databázi webu. Podporuje export a výmaz osobních údajů v nástrojích WordPressu, lhůty pro anonymizaci neaktivních dárců a souhlas s marketingem. Text pro zásady ochrany osobních údajů navrhne v Nastavení → Soukromí.

== Changelog ==

Úplný seznam změn je v souboru CHANGELOG.md v repozitáři: https://github.com/novlib/Donate-cz/blob/main/CHANGELOG.md
