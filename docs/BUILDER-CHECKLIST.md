# Kontrolní seznam: page buildery, jazyky a síť webů

Ruční kontrola před vydáním (zadání kap. 12.3 a milník M9). Tyto kontroly nejdou
spustit automaticky, protože buildery ani jazykové pluginy nejsou součástí
testovacího prostředí. Ke každému bodu zapište výsledek (OK / chyba + popis),
verzi builderu a datum.

Před začátkem:

- Zkušební web s HTTPS, plugin v **testovacím režimu**, brána „Testovací“ nebo
  testovací účty bran, aspoň jedna aktivní kampaň s cílem.
- `define( 'SCRIPT_DEBUG', false );` (načítají se minifikované soubory). Jedno
  kolo zopakujte se `SCRIPT_DEBUG` zapnutým.
- Otevřená vývojářská konzole prohlížeče: nesmí se objevit chyba JavaScriptu
  ani požadavek na cizí doménu (CDN, písma, měřicí skripty).

## Společné kontroly pro každý builder

Proveďte v Divi 4, Divi 5, Bricks a Elementoru (a pokud je používáte, i ve
WPBakery a Beaver Builderu).

| # | Kontrola | Očekávaný výsledek |
|---|---|---|
| 1 | Vložte `[donate_form]` do modulu Shortcode (Elementor: widget Shortcode; Bricks: prvek Shortcode; Divi: modul Kód nebo Text). | Formulář se na webu zobrazí s kampaní z nastavení. |
| 2 | Totéž do modulu Text / Code s typografickými uvozovkami: `[donate_form id=“123” layout=”stepper”]` (zkopírujte z Wordu). | Atributy se přečtou správně (kampaň 123, krokový formulář). |
| 3 | Vizuální editor builderu (náhled při úpravách). | Formulář se ukáže jako náhled; tlačítko neodesílá a žádná brána se nevolá. |
| 4 | Dokončete testovací dar na webu (jednorázový, kartou i převodem). | Přesměrování na bránu a zpět, stránka poděkování ukáže výsledek, přijde e-mail. |
| 5 | Formulář ve vyskakovacím okně (Elementor Popup, Bricks Popup, Divi overlay / Popups for Divi). | Po otevření okna formulář funguje (výběr částky, kroky, odeslání). Stačí jedna inicializace, nic se nespustí dvakrát. |
| 6 | Formulář v záložkách nebo akordeonu, který je na začátku zavřený. | Po otevření záložky formulář funguje. |
| 7 | Dva formuláře na jedné stránce (různé kampaně). | Každý odesílá na svou kampaň, chyby se ukazují u správného formuláře. |
| 8 | `[donate_button]` s volbou otevřít formulář v okně a `[donate_campaign show_form="modal"]`. | Okno se otevře, jde zavřít klávesou Esc, fokus se vrátí na tlačítko. |
| 9 | `[donate_progress live="1"]` a `[donate_stats]` po zaplaceném daru. | Částka se aktualizuje (po vypršení mezipaměti nebo obnovení). |
| 10 | Stránka s formulářem v mezipaměti (WP Rocket, LiteSpeed, W3TC nebo mezipaměť hostingu). | Odeslání funguje i z uložené stránky (token se načítá zvlášť). |
| 11 | Motiv builderu přepisuje styly tlačítek a polí. | Formulář je čitelný, pole jsou dost velká, vzhled odpovídá předvolbě. |
| 12 | Mobil (šířka 375 px) a ovládání jen klávesnicí. | Vše jde vyplnit, fokus je vidět, nic nepřetéká. |

## Specifika jednotlivých builderů

- **Divi 4:** modul Kód i modul Text; Divi Theme Builder (formulář v šabloně patičky).
- **Divi 5:** totéž v novém editoru; ověřte, že se náhled v editoru nepokouší o platbu.
- **Bricks:** prvek Shortcode i Code (se zapnutým spouštěním kódu); Bricks šablona a popup.
- **Elementor:** widget Shortcode, widget Text Editor, Elementor Popup a šablona Theme Builderu; Elementor s vypnutým „Improved Asset Loading“ i se zapnutým.
- **Gutenberg:** bloky z kategorie Widgety (formulář, tlačítko, plnění kampaně…) a blok Shortcode.

## Vícejazyčný web (Polylang nebo WPML)

Viz OPEN-QUESTIONS 129 a 130.

| # | Kontrola | Očekávaný výsledek |
|---|---|---|
| 13 | Přeložte kampaň do angličtiny. | Anglická stránka ukazuje přeložený název a popis a stejnou vybranou částku jako česká. |
| 14 | Přeložte texty ve skupině „Donate CZ“ (souhlas, text v patičce e-mailu). | Na anglické stránce se zobrazí přeložené texty. |
| 15 | Dar z anglické stránky. | V detailu daru je jazyk `en_US`; poděkování přijde anglicky, e-mail správci česky. |
| 16 | Stránka poděkování a portálu mají anglický překlad. | Po daru z anglické stránky skončí dárce na anglické stránce poděkování. |
| 17 | Seznam uživatelů v češtině. | Role se jmenuje „Správce darů“. |

## Síť webů (multisite)

Viz OPEN-QUESTIONS 131.

| # | Kontrola | Očekávaný výsledek |
|---|---|---|
| 18 | Aktivace pro celou síť. | Aktivace projde, každý web má vlastní tabulky `wp_N_dcz_*` a vlastní nastavení. |
| 19 | Založení nového webu v síti. | Nový web má tabulky pluginu hned po založení. |
| 20 | Smazání webu. | Tabulky `wp_N_dcz_*` smazaného webu zmizí. |

## Další funkce M9

| # | Kontrola | Očekávaný výsledek |
|---|---|---|
| 21 | Čerstvá instalace, otevřete administraci. | Upozornění „Vytvořit stránky“; po kliknutí vzniknou dvě stránky a nastaví se v nastavení. |
| 22 | Portál dárce: vyžádejte si e-mail a přihlaste se kódem. | Kód z e-mailu přihlásí; druhé použití kódu i odkazu selže. |
| 23 | Zapněte „Doplňovat údaje firmy z ARES“ a zadejte IČO své organizace. | Prázdný název firmy a adresa se doplní; vyplněná pole se nepřepíšou. Viz OPEN-QUESTIONS 132. |
| 24 | Plugin Check (plugin „Plugin Check“ z WordPress.org, kategorie Plugin repo a Security). | Žádné chyby; varování zapište do OPEN-QUESTIONS 133. |

## Záznam výsledků

| Datum | Builder / plugin a verze | Body | Výsledek | Poznámka |
|---|---|---|---|---|
| | | | | |
