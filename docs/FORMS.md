# Formulář kampaně

Každá kampaň má vlastní darovací formulář. Skládá se z bloků přímo v editoru
kampaně (Donate CZ → Kampaně → upravit kampaň).

## Vložení na web

- Shortcode `[donate_cz_form id="abc123"]`, kde abc123 je šestiznakový
  identifikátor formuláře. Hotový shortcode s tlačítkem Kopírovat najdete
  v editoru kampaně.
- Nebo blok „Darovací formulář“ v editoru stránky.

Formulář přijímá dary, jen když je kampaň **publikovaná** a v nastavení kampaně
je zapnutý přepínač **Přijímá dary**.

## Bloky

Nová kampaň začíná výchozím formulářem. Bloky přidáte tlačítkem **+** uvnitř
formuláře, přesunete šipkami a nastavíte v pravém panelu (Nastavení bloku).

| Blok | K čemu je |
| --- | --- |
| Částka | Nabízené částky, vlastní částka, volba jednorázově / měsíčně. |
| Jméno a příjmení, E-mail | Povinné údaje dárce, nejdou odstranit. |
| Telefon, Adresa | Nepovinné, adresa je potřeba pro potvrzení o daru. |
| Způsoby platby | Metody, typ platby, název plánu, pevná částka. |
| Souhlas | Souhlas se zpracováním údajů. Povinný, nejde odstranit ani předem zaškrtnout. |
| Tlačítko Darovat | Odeslání formuláře, nejde odstranit. |
| Textové pole, Dlouhý text, Číslo, Webová adresa, Datum a čas, Zaškrtávací pole, Výběr | Vlastní pole. Odpověď se uloží k daru a je v detailu daru a v exportu CSV. |
| Nadpis, Text, HTML, Obrázek | Obsah mezi poli (HTML projde bezpečnostním filtrem). |
| Konec stránky | Ve vícekrokovém formuláři začíná nový krok. |
| Anonymní dar, Úhrada poplatku, Potvrzení o daru, Věnování, Zpráva, Souhlas s novinkami | Volitelné části formuláře. Když blok ve formuláři chybí, volba se dárci nenabízí. |

### Volby každého pole

- **Povinné**, **chybová zpráva**, **zástupný text**, **nápověda** pod polem.
- **Výchozí hodnota** (u zaškrtávacích polí „Ve výchozím stavu zaškrtnuto“).
  Souhlasy se nikdy nezaškrtávají předem (GDPR).
- **Vzor vstupu** (regulární výraz) a **maximální počet znaků**.
- **Šířka** 100 / 75 / 50 / 25 %. Na mobilu mají všechna pole plnou šířku.
- **Pokročilé**: CSS třída a vlastní CSS bloku.
- **Klíč pole**: pod tímto názvem se odpověď uloží a exportuje. Po prvních
  darech ho neměňte.

### Blok Částka

- Rozvržení **mřížka** nebo **seznam**, počet sloupců 1–4 (Automaticky = podle
  šířky).
- **Nabízené částky** (nejvýš 8), každá může mít popis a obrázek. Bez nich se
  nabízejí navrhované částky z nastavení kampaně.
- **Předvybraná částka**, **vlastní částka** (povolit / nepovolit) s nejnižší
  a nejvyšší hodnotou.
- **Vzhled**: jen text, s ikonou výběru (fajfka, kroužek, srdce) nebo s obrázky.

### Blok Způsoby platby

- **Platební metody tohoto formuláře**: nabízejí se jen právě aktivní metody
  (i z add-onů). Bez výběru platí metody kampaně.
- **Typ platby**: jednorázově, měsíčně nebo obojí. Měsíční dary se strhávají
  každý měsíc.
- **Volba měsíčního daru**: dvě dlaždice, nebo jedno zaškrtávací pole s vlastním
  popiskem; v bloku Částka nebo v bloku Způsoby platby.
- **Název plánu**: název měsíčního daru, který dárci ukáže Stripe.
- **Ukončit měsíční dar po** N platbách (0 = běží, dokud ho dárce nezruší).
- **Typ částky**: volí dárce, pevná částka, nebo podle jiného pole (Číslo nebo
  Výběr s klíčem pole, hodnota v celých korunách) s nejnižší
  částkou.

Jméno, e-mail a telefon dárce předává plugin bráně vždy z pevných bloků, takže
je není potřeba nijak mapovat.

Nevyplněné volby bloků se řídí nastavením kampaně pod editorem. Server přijme
jen to, co formulář nabízí: částku mimo nabídku, jinou frekvenci nebo metodu
odmítne. Minimum pro platbu kartou platí vždy.

## Automaticky uložená verze

Po převodu kampaní na bloky (verze 1.0.8) plugin smazal starší automaticky
uložené verze kampaní, takže editor už nenabízí obnovit text z doby před
formuláři. Pokud se hláška „Existuje automaticky uložená verze“ objeví později,
týká se vašich vlastních neuložených úprav.
