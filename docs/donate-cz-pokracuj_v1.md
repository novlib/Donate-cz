# Prompt pro Claude Code: pokračování vývoje pluginu Donate CZ

Vlož do Claude Code spuštěného v kořeni repozitáře pluginu Donate CZ. Odpovídej česky.

---

## Kontext

Pokračujeme ve vývoji WordPress pluginu **Donate CZ** (admin menu: Nástěnka, Kampaně, Dary, Dárci, Bankovní převody, Potvrzení, Reporty, Nastavení, Nástroje). Plugin staví na SureDonation (formuláře se editují v blokovém editoru s bloky Celé jméno, E-mail, Částka daru, Platba, Zaškrtávací políčko, Donate Button, Anonymní dar atd.; podporuje Stripe a PayPal, testovací a živý režim).

Nejdřív projdi kód a stávající strukturu (admin stránky, CPT/tabulky kampaní, dary, dárců, nastavení plateb, bankovní převody Fio, potvrzení/PDF). Pak navrhni krátký plán po fázích, nech mě ho odsouhlasit a implementuj po fázích, každá fáze samostatný commit. Neměň nesouvisející části. Dodržuj WordPress coding standards, sanitizaci/escapování, nonce a kontrolu oprávnění, překlady přes text domain (čeština jako výchozí).

## Úkoly

### 1. Kampaně = formuláře se shortcodem
- Nově založená kampaň je zároveň formulář pro výběr příspěvků.
- Ke každému formuláři se vygeneruje **jedinečný shortcode** ve formátu `donate-cz_form_id_xxxxxx`, kde `xxxxxx` je vygenerované unikátní ID formuláře. Shortcode se vkládá do webu a vykreslí daný formulář.
- ID/shortcode se zobrazí jako sloupec v přehledu kampaní (s tlačítkem „Kopírovat").
- Přepínač **„Přijímá dary"** se nově nastavuje v editaci formuláře a **není vázán na Stav publikace**.
- Zajisti zpětnou kompatibilitu: existující kampaně dostanou ID a shortcode migrací při aktualizaci pluginu.

### 2. Nástěnka
- Odstranit zaškrtávátko **„Zahrnout testovací dary"**. Pravidlo: v testovacím režimu se všude zobrazují testovací dary, v živém režimu všechny online dary bez testovacích. Použij jednotnou helper funkci pro toto filtrování a uplatni ji na nástěnce, v Darech, Dárcích, Reportech i exportech. Totéž zaškrtávátko je i v Dárcích, tam také odstranit.
- Přidat na nástěnku výběr/filtr **darů podle konkrétní kampaně (formuláře)**, včetně volby „Všechny kampaně". Filtr ovlivní statistiky, graf i tabulku Nedávné dary.

### 3. Barevné rozlišení Stavu daru
Barevné odlišení stavů se neprojevuje na nástěnce ani jinde. Oprav a sjednoť podle designu: https://claude.ai/artifact/3e5jijTPpF1EjGwwxKFPwo#page-dcb81aee8d83 (otevři a převezmi barvy/štítky). Udělej jednu sdílenou komponentu/CSS třídy pro stavový štítek a použij ji všude (nástěnka, Dary, detail daru, Dárci, Reporty). Zkontroluj, že CSS se načítá i na stránkách pluginu (enqueue) a není přebíjeno.

### 4. Bankovní převody
Položku **„Bankovní převody"** odstranit z horního i bočního menu a přesunout do **Nastavení > Platby** pod názvem **„Fio - Bankovní převod"**. Zachovat veškerou funkčnost a zajistit přesměrování starých URL.

### 5. Platební brány jako Add-ons
- V jádru pluginu zůstane výchozí podpora **Stripe a PayPal**. Zbylé brány (např. Fio/bankovní převod, GoPay, Comgate, ostatní dle návrhu) se budou řešit jako samostatné **Add-ons**.
- Navrhni a implementuj jednotné rozhraní pro platební add-on (registrace brány, nastavení, hooky) a vytvoř **samostatné add-on pluginy pro jednotlivé brány**, každý s vlastní složkou/zipem.
- V **Nastavení > Platby > Způsob platby** bude správa add-onů: seznam dostupných, **instalace, aktivace, deaktivace a aktualizace přímo z pluginu**.
- Do budoucna budou add-ony placené (roční poplatek). Připrav architekturu licencování.

### 6. Licenční portál (návrh)
Zatím nemám detailní zadání. **Navrhni řešení a doporuč variantu** (např. vlastní licenční server vs. Freemius vs. EDD Software Licensing/Lemon Squeezy) s porovnáním nákladů a složitosti. Zahrň:
- licence pro plugin Donate CZ i pro jednotlivé add-ony, roční předplatné, obnovy, upomínky,
- aktivace/deaktivace na doméně, limit webů, ověření licence a automatické aktualizace přes WP update API,
- správa licence v administraci pluginu (zadání klíče, stav, expirace),
- co se stane po vypršení licence (funguje dál, nedostává aktualizace),
- přehled datového modelu a API endpointů.
Výstup: dokument s doporučením a plán implementace. Kód licenčního klienta ve fázi, kterou odsouhlasím.

### 7. Editace formuláře kampaně
Formulář se skládá v blokovém editoru. Zachovej a přehledně zpřístupni tyto možnosti (podle přiložených screenshotů):
- **Pole**: výběr data/času, Gift Aid, zalomení stránky, text, e-mail, číslo, zaškrtávací políčko, rozbalovací nabídka, adresa, telefon, URL, komentář dárce, nadpis, HTML, obrázek, anonymní dar, pokrytí poplatků za zpracování, Donate Button. Každý blok: povinné, chybová zpráva, zástupný text, nápověda, výchozí hodnota, vzor vstupu, max. počet znaků, šířka 100/75/50/25 %, pokročilé (CSS třída, vlastní CSS).
- **Částka daru**: rozvržení (seznam/mřížka), počet sloupců 1–4, vlastní částka (min/max), popis částky, ikona výběru, typ možnosti (ikona/obrázek), editace předdefinovaných částek.
- **Platba**: typ částky (pevná/dynamická podle jiného pole + minimum), typ platby (jednorázově/opakovaně/obojí), fakturační interval (denně/týdně/měsíčně/ročně), název plánu, zastavit předplatné po, štítek zaškrtávátka opakování, umístění volby opakování (blok částky/blok platby), platební metody formuláře (jen aktivní brány včetně add-onů), mapování polí jméno/e-mail/telefon zákazníka.
- **Nastavení formuláře** a **Formulář pro dar** (přepínač „Přijímá dary" viz bod 1).
- Odstraň hlášku o automaticky uložené verzi nebo ji zpracuj rozumně. Čeština všude (místa, kde zůstává „Payment", „I agree to the terms and conditions", „Make my donation anonymous", „Subscription Plan", „Please enter a valid email address", „Donate Button" apod., přelož).

### 8. Dárci: štítky
Nerozumím, k čemu štítky u dárců slouží. Vysvětli mi v odpovědi (a stručně jako nápovědu v UI) účel a příklady použití (např. „pravidelný dárce", „firma", „VIP", „newsletter", „vyžaduje potvrzení") a jak se přiřazují, filtrují a exportují. Pokud je funkce nedodělaná, dodělej: přiřazení štítků u dárce, hromadné přiřazení, filtr, zobrazení v exportu CSV.

### 9. Roční potvrzení: editace PDF
Přidat možnost **upravit šablonu PDF ročního potvrzení o daru** s **náhledem**: úprava textů (hlavička, odstavce, patička), logo a údaje organizace, podpis/razítko, použitelné zástupné proměnné (jméno dárce, adresa, částka, rok, seznam darů, číslo potvrzení), tlačítko „Náhled PDF" s ukázkovými daty a „Obnovit výchozí". Šablona se použije při generování potvrzení.

## Pracovní postup
1. Prozkoumej kód, shrň aktuální stav a rozděl práci do fází (1–4 rychlé opravy; 5 a 7 větší; 6 návrh; 8–9 doplňky).
2. Počkej na mé schválení plánu, potom implementuj fázi po fázi s commity.
3. Po každé fázi uveď, co jsi změnil, jak to otestovat (včetně testovacího i živého režimu) a co zbývá.
4. Pokud něco ze zadání není jasné, zeptej se, než budeš hádat.
