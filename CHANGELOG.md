# Changelog

Všechny podstatné změny tohoto projektu se zapisují do tohoto souboru.

Formát vychází z [Keep a Changelog](https://keepachangelog.com/cs/1.1.0/)
a projekt používá [sémantické verzování](https://semver.org/lang/cs/).

## [Unreleased]

## [1.0.8] - 2026-12-14

Milník M12. Fáze a rozhodnutí jsou v `docs/OPEN-QUESTIONS.md`, oddíl M12.

### Added

- Nástěnka: výběr **kampaně** vedle období („Všechny kampaně“ nebo jedna kampaň). Filtr mění dlaždice, graf i tabulku Nedávné dary.
- Detail daru čekajícího na bankovní převod odkazuje na stránku **Fio – Bankovní převod** (pro Správce darů, který nevidí Nastavení).
- **Kampaň je formulář s vlastním shortcodem** `[donate_cz_form id="a1b2c3"]`. ID má šest znaků (a–z, 0–9), je jedinečné a nemění se. Shortcode je v editoru kampaně a v novém sloupci **Shortcode** v seznamu kampaní, oboje s tlačítkem **Kopírovat**. Funguje v libovolné stránce, příspěvku i modulu page builderu. Starý `[donate_form id="…"]` funguje dál.
- Existující kampaně dostanou ID formuláře automaticky při aktualizaci (migrace databáze 12), nové kampaně hned při založení a kopie kampaně vždy nové ID.
- **Štítky dárců:** v seznamu Dárci lze označit více dárců (zaškrtávací pole) a štítek jim najednou **přidat** nebo **odebrat**. Filtr Štítek je výběr ze všech používaných štítků s počtem dárců a kliknutí na štítek v tabulce vyfiltruje dárce s tímto štítkem. Nápověda „K čemu slouží štítky?“ je v seznamu dárců a u pole Štítky v detailu dárce, které nabízí už používané štítky. Hromadná změna vyžaduje oprávnění ke správě dárců a zapisuje se do auditního logu (bez osobních údajů).
- **Šablona PDF potvrzení** (Nastavení → Potvrzení → Šablona PDF potvrzení): nadpis, logo, texty nad a pod údaji, místo vydání, podpis, razítko nebo podpis jako obrázek a nová patička stránky. Texty mohou obsahovat **zástupné proměnné** (`{donor_name}`, `{donor_address}`, `{amount}`, `{year}`, `{donation_list}`, `{receipt_number}`, `{issue_date}`, `{organization_name}` a další), které se vkládají kliknutím. **Náhled PDF** ukáže ukázkové roční potvrzení s hodnotami z formuláře ještě před uložením (vždy s vodoznakem TEST – NEPLATNÉ). **Obnovit výchozí** vrátí šablonu do původního stavu. Logo a razítko se vybírají z knihovny médií.
- Dokumentace: návrh licencování placených add-onů s porovnáním variant a doporučením (`docs/LICENSING.md`, jen návrh, bez kódu).
- **Správce add-onů** (Nastavení → Platby → Add-ony): seznam oficiálních add-onů platebních bran se stavem, verzí a licencí a tlačítky Nainstalovat a aktivovat, Aktualizovat, Aktivovat, Deaktivovat a Zkontrolovat nové verze. Balíčky se stahují z GitHubu a před instalací se ověřuje jejich podpis. Nainstalované add-ony se aktualizují i v Nástěnka → Aktualizace.
- Upozornění, když web má klíče brány, jejíž add-on není aktivní, s tlačítkem pro instalaci. Notifikace takové brány dostanou dočasnou chybu 503, aby je brána poslala znovu.
- Pro vývojáře: API pro add-ony bran (`dcz_gateways` s `GatewayContext`, verze 1) a připravené místo pro licence add-onů.
- Editor kampaně: přepínač **Přijímá dary**. Kampaň přijímá dary jen tehdy, když je publikovaná a přepínač je zapnutý. U vypnutého přepínače se volí, jak se kampaň ukáže (Pozastaveno, Ukončeno, Archivováno).
- **Formulář kampaně se skládá z bloků (základ, F7a).** Darovací formulář kampaně je uložený v obsahu kampaně jako bloky (částka, jméno, e-mail, telefon, adresa, potvrzení o daru, anonymita, vzkaz, věnování, platební metody, úhrada poplatků, souhlas, marketing, tlačítko a nově i **vlastní pole**: text, víceřádkový text, číslo, webová adresa, datum a čas, zaškrtávací pole, výběr) a obsahové bloky (nadpis, odstavec, HTML, obrázek). **Konec stránky** dělí formulář na kroky. Každé pole může mít vlastní popisek, nápovědu, zástupný text, chybovou hlášku, povinnost, šířku (100/75/50/25 %), třídu CSS a vlastní CSS jen pro svůj blok. Hodnoty vlastních polí se ukládají k daru (detail daru, export CSV „Pole formuláře“, export osobních údajů) a při anonymizaci dárce se mažou.
- **Editor formuláře v Gutenbergu (F7b).** V editoru kampaně je formulář jako blok **Darovací formulář** a jeho pole jako bloky ve skupinách Darovací formulář, Vlastní pole a Obsah formuláře. Bloky se přidávají, odebírají a přesouvají myší. V postranním panelu se nastavuje popisek, zástupný text, nápověda, chybová hláška, povinnost, šířka, klíč pole, vzor, rozsah čísla, typ data, možnosti výběru a u obrázku výběr z knihovny médií. Vlastní CSS a třída CSS jsou v části Pokročilé. Povinné bloky (částka, jméno, e-mail, platební metody, souhlas, tlačítko) nejde smazat. Nová kampaň začíná výchozím formulářem. V editoru kampaně se nabízejí jen bloky formuláře a bloky formuláře nejdou vložit jinam.
- **Volby bloků Částka a Způsoby platby (F7c).**
  - Blok **Částka**: rozvržení mřížka nebo seznam, 1–4 sloupce, vlastní nabízené částky s popisem a obrázkem (nejvýš 8), předvybraná částka, povolení vlastní částky s nejnižší a nejvyšší hodnotou, vzhled jen text, s ikonou výběru (fajfka, kroužek, srdce) nebo s obrázky.
  - Blok **Způsoby platby**: platební metody formuláře (jen aktivní, včetně add-onů), typ platby (jednorázově, měsíčně, obojí), umístění a vzhled volby měsíčního daru (dvě dlaždice nebo jedno zaškrtávací pole s vlastním popiskem, v bloku Částka nebo Způsoby platby), název plánu u brány, ukončení měsíčního daru po zadaném počtu plateb a typ částky: volí dárce, pevná, nebo podle jiného pole (Číslo nebo Výběr) s nejnižší částkou.
  - Nevyplněné volby se řídí nastavením kampaně. Server přijme jen to, co formulář nabízí: pevnou částku a částku z pole počítá sám, nikdy je nebere z požadavku. Minimum pro platbu kartou platí vždy.
- **Dokončení formulářů z bloků (F7d).**
  - Pevné bloky formuláře mají nápovědu pod polem. Anonymní dar, Úhrada poplatku a Potvrzení o daru můžou být ve výchozím stavu zaškrtnuté. Souhlasy nikdy (GDPR).
  - Blok Jméno a příjmení má vlastní chybovou zprávu. Šířku lze nastavit i u bloků Jméno a příjmení, Adresa, Věnování, Tlačítko Darovat a Obrázek.
  - Editor kampaně po aktualizaci nenabízí obnovit automaticky uloženou verzi z doby před formuláři (staré automatické uložení se smaže).
  - Návod pro správce webu: docs/FORMS.md.

### Changed

- Texty, podpis a obrázek razítka potvrzení se přesunuly z Nastavení potvrzení do nové stránky Šablona PDF potvrzení. Uložené hodnoty zůstávají.
- **Testovací dary podle režimu webu:** v testovacím režimu se na Nástěnce, v Darech, Dárcích, Reportech, v seznamu kampaní i v exportech CSV ukazují a počítají jen testovací dary, v ostrém režimu jen ostré. Přepínač **Zahrnout testovací dary** (Nástěnka, Dárci, Reporty) a filtr Ostré/Testovací v Darech byly odstraněny. V testovacím režimu to Nástěnka a Reporty oznamují větou se štítkem Test. Mění rozhodnutí z verze 1.0.7, podrobnosti jsou v `docs/OPEN-QUESTIONS.md`, bod 180.
- **Bankovní převody** zmizely z levého menu i z horních záložek. Stránka se jmenuje **Fio – Bankovní převod** a je v Nastavení → Platby (přepínač „Brány a způsoby platby / Fio – Bankovní převod“). Adresa stránky i potřebné oprávnění zůstaly, takže staré odkazy fungují a Správce darů stránku dál otevře z upozornění na Nástěnce.
- **Brány GoPay, Comgate, ThePay, Pays, GP webpay (i Fio banka) a ČSOB už nejsou součástí Donate CZ.** Každá je samostatný add-on (`donate-cz-gopay`, `-comgate`, `-thepay`, `-pays`, `-gpwebpay`, `-csob`), který se instaluje v Nastavení → Platby → Add-ony. Klíče a nastavení zůstávají. **Po aktualizaci nainstalujte add-on každé brány, kterou používáte**, jinak přes ni nepůjde platit (upozornění v administraci nabídne instalaci). Stripe, PayPal a bankovní převod zůstávají v jádru.
- **Popis kampaně má vlastní pole „Popis kampaně“** v editoru kampaně, protože obsah kampaně teď tvoří formulář. Aktualizace (migrace databáze 13) převede **všechny kampaně**: dosavadní obsah přesune do pole Popis kampaně a do obsahu vloží formulář, který odpovídá dosavadnímu nastavení kampaně (vzkaz, anonymita, věnování). Vzhled a chování formulářů zůstávají stejné.
- Volby **Povolit anonymní dary**, **Povolit vzkaz** a **Povolit věnování** zmizely z nastavení kampaně. Nahrazují je bloky Anonymní dar, Vzkaz a Věnování ve formuláři (migrace je do formuláře převedla podle dosavadního nastavení).

### Fixed

- Testy na PHP 8.6 hlásily zastaralou konstantu `NAMESPACE` (třídy RestApi, AdminAuth, Blocks). Konstanty jsou přejmenované, adresy REST API ani názvy bloků se nemění.
- Štítky stavu daru (Zaplaceno, Čeká na platbu, Selhalo, Vráceno, Zrušeno) byly na Nástěnce, v Darech i v Dárcích šedé. Starší styl administrace přebíjel barvy. Štítky mají barvy a ikony podle designu a stejný vzhled je i v detailu daru, v detailu dárce (dary, měsíční dary, stav dárce) a v Reportech (neúspěšné platby).
- Český překlad věty „All details needed in the current payment mode are set.“ (popisek stavu brány) ukazoval nesouvisející text o výměně šifrovacího klíče.
- Stránky bez položky v menu (**Fio – Bankovní převod**, **Add-ony**, **Šablona potvrzení**) nešly otevřít: WordPress hlásil „Nemáte oprávnění pro přístup na tuto stránku“. Plugin je z menu odebíral dřív, než WordPress ověřil přístup. Teď je odebírá až potom (`admin_head`), adresy ani oprávnění se nemění.
- Bezpečnostní aktualizace vývojových nástrojů (nejsou součástí ZIP pluginu): `composer/composer` 2.11.4 (GHSA-9hpw-685q-356f) a `css-what` 8.1.0 (GHSA-2xp8-p559-r942, GHSA-9j36-46c5-8qff).
- Hlavička „Tested up to“ v `readme.txt` je 7.2 (aktuální WordPress, instalační testy na něm procházejí).

## [1.0.7] - 2026-12-07

### Fixed

- Seznam Dárci ukazoval u dárce s testovacím darem 0 darů, 0 Kč a poslední dar „—“, přestože detail dar se stavem Zaplaceno zobrazoval. Stejné nuly byly v souhrnu detailu, ve sloupcích Vybráno a Dary u kampaní a na Nástěnce.
  - **Příčina:** uložené souhrny dárce počítaly jen ostré dary a seznam dárců četl právě je. Kampaně, Nástěnka a Reporty brali jen dary v aktuálním režimu webu.
  - **Oprava:** seznam dárců, detail dárce, Nástěnka, Reporty a seznam kampaní teď počítají dotazem nad dary podle jednoho pravidla. Počítají se jen dokončené dary (zaplacené a částečně vrácené) v CZK po odečtení vrácených částek. Čekající a neúspěšné dary jsou vidět v detailu se svým stavem, ale do součtů se nepočítají. Podrobnosti jsou v `docs/OPEN-QUESTIONS.md`, bod 179.

### Added

- Přepínač **Zahrnout testovací dary** v seznamu Dárci, v detailu dárce a na Nástěnce. Výchozí stav: v testovacím režimu webu zapnuto, v ostrém režimu vypnuto. Testovací dary mají štítek **Test** a součty, které je obsahují, to uvádějí i s jejich počtem.
- Tlačítko **Přepočítat souhrny** v Nástroje → Stav systému. Přepočet proběhne také automaticky po každé aktualizaci pluginu.
- Hlavička administrace ukazuje v ostrém režimu zelený odznak **Online režim** se zelenou tečkou.

### Changed

- Reporty: volbu Ostré/Testovací nahradil stejný přepínač **Zahrnout testovací dary**. Název exportu CSV uvádí, když čísla obsahují testovací dary.
- Veřejné plnění kampaně (shortcode a blok) se nemění a dál počítá jen dary v režimu webu.

## [1.0.6] - 2026-12-06

### Added

- Generátor klíče `DCZ_ENCRYPTION_KEY`:
  - **Kde:** tlačítko **Vygenerovat klíč** v Nástroje → Stav systému u řádku „Šifrování tajných údajů“; odkaz s krátkým návodem je v Nastavení → Bezpečnost.
  - **Komu:** jen administrátorům a jen dokud konstanta chybí.
  - **Jak vzniká:** klíč vytvoří prohlížeč (`crypto.getRandomValues()`, 64 hexadecimálních znaků). Nikam se neodesílá ani neukládá a po opuštění stránky zmizí.
  - **Co uvidíte:** hotový řádek pro `wp-config.php`, tlačítko Kopírovat a postup (kam řádek vložit, zálohovat do správce hesel, vlastní klíč pro každý web, pak obnovit Stav systému). Bez HTTPS se zobrazí varování.
  - **Když je klíč nastaven:** místo generátoru jen informace o tom a upozornění, že změna klíče znamená znovu zadat uložené tajné údaje bran.
- Nástroje → Stav systému má řádek **Aktualizace**: čas poslední kontroly GitHubu, nalezená verze, výsledek ověření SHA-256 a podpisu a poslední chyba. Tlačítko **Zkontrolovat aktualizace teď** se zeptá GitHubu hned a ověří nejnovější balíček, nic neinstaluje.

### Changed

- Stav systému už nevytváří šifrovací klíč na serveru při každém zobrazení stránky; nahradil ho generátor v prohlížeči.

### Fixed

- WordPress nenabízel nové vydání až 12 hodin po jeho zveřejnění a nepomohlo ani tlačítko „Zkontrolovat znovu“: plugin vracel seznam vydání z vlastní mezipaměti. „Zkontrolovat znovu“ v Nástěnka → Aktualizace a nové tlačítko ve Stavu systému teď mezipaměť obejdou. Limit dotazů GitHubu se dál dodržuje.
- Odmítnutý `DCZ_GITHUB_TOKEN` (HTTP 401) se ve Stavu systému pojmenuje (bez hodnoty tokenu). Dosud se jen tiše zapsal do logu jako „HTTP 401“.

## [1.0.5] - 2026-12-06

### Changed

- Nastavení → E-maily: místo 27 záložek vedle sebe jsou tři: **Odesílatel a vzhled** (společné pro všechny e-maily), **E-maily dárcům** a **E-maily správcům**. E-mail k úpravě se vybírá z roletky rozdělené podle témat (Dary, Bankovní převod, Měsíční dary, Potvrzení…). U každého e-mailu je vidět, zda je zapnutý a zda má vlastní, nebo výchozí text. Značky se do textu vkládají kliknutím. Náhled, zkušební e-mail a „Obnovit výchozí text“ jsou přímo u e-mailu. Po uložení zůstane otevřený stejný e-mail. Pole „Upozornění správci posílat na“ je v záložce E-maily správcům. Uložená nastavení se nemění.
- Levé menu: **Nástěnka** je první položkou nad Kampaněmi a kliknutí na „Donate CZ“ otevře Nástěnku (dosud Kampaně).
- Nástroje → Stav systému, řádek **Složka potvrzení**: hlášky rozlišují, zda konstanta `DCZ_RECEIPTS_DIR` chybí (s cestou složky, kterou plugin používá, a upozorněním na konstantu s podobným názvem), je prázdná nebo není absolutní cesta, složka je mimo `open_basedir`, neexistuje, není zapisovatelná, je uvnitř webového kořene, nebo je vše v pořádku. Každá hláška uvádí zjištěnou cestu. Postup je v `docs/GATEWAYS.md`.

### Fixed

- Upozornění na Nástěnce o složce potvrzení zůstávalo až 12 hodin staré i po úpravě `wp-config.php`. Teď se obnoví hned po změně konstanty `DCZ_RECEIPTS_DIR`, `open_basedir` nebo verze pluginu a při každém otevření Stavu systému.
- Stav systému hlásil složku potvrzení z `DCZ_RECEIPTS_DIR` jako v pořádku, i když neexistovala nebo do ní PHP nemohlo zapisovat.

## [1.0.4] - 2026-12-06

### Added

- Nástroje → Stav systému popisuje formát konstanty `DCZ_ENCRYPTION_KEY`: alespoň 32 znaků, doporučeno 64 hexadecimálních znaků. Dokud konstanta chybí, nabídne hotový řádek pro `wp-config.php` s novým náhodným klíčem a tlačítkem Kopírovat. Klíč se neukládá a nastavený klíč se nikdy nezobrazí. Krátký klíč hlásí varování. Postup je popsaný v `docs/GATEWAYS.md`.

### Changed

- Kampaně: o tom, zda je kampaň zveřejněná, rozhoduje jen stav příspěvku WordPressu (Publikováno, Koncept, Soukromé, Čeká na schválení, Koš). Sloupec **Stav** v seznamu kampaní ho ukazuje stejně jako Rychlé úpravy a editor.
- Kampaně: vlastní pole kampaně se jmenuje **Příjem darů** a má hodnoty Přijímá dary, Pozastaveno, Ukončeno a Archivováno. Má samostatný sloupec, u nezveřejněné kampaně je prázdný. Hodnota „Koncept“ v něm už není.
- Kampaně: hromadné akce se jmenují „Příjem darů: …“. Kopie kampaně je koncept a nastavení příjmu darů si ponechá.
- Položka menu „Přehled“ se jmenuje **Nástěnka**, stejně jako záložka v záhlaví pluginu. Odkaz ve widgetu nástěnky WordPressu zní „Otevřít nástěnku“.
- Štítek **Testovací režim** je na všech stránkách pluginu na stejném místě: v pravém horním rohu záhlaví. Na úzké obrazovce se zalomí pod záložky. Zobrazuje se i v seznamu a editoru kampaní. Blokový editor je posunutý pod záhlaví. Štítek odkazuje na nastavení platebního režimu (Nastavení → Obecné → Organizace) pro uživatele, kteří ho smějí změnit.
- Nastavení → Platby: místo textu „Připraveno / Nenastaveno“ má každá brána barevný puntík pro aktuální platební režim: zelený plný = připraveno, oranžový poloviční = částečně, červený kroužek = nenastaveno. Čtečky obrazovky stav přečtou textem. Tooltip vyjmenuje chybějící údaje nebo údaje v neočekávaném formátu (bez hodnot). Bankovní převod je zelený, když je vyplněný účet.
- Nastavení → Platby: záložky jsou ve dvou pevných řádcích. První řádek: Způsoby platby, Měsíční dary, Bankovní převod a párování. Druhý řádek: jednotlivé brány. Řádek, který se nevejde, se posouvá do strany a nezalamuje se.

### Fixed

- Brána se mohla hlásit jako „Nenastaveno“ a nepřijímat platby, i když byly klíče uložené a v poli se zobrazovaly maskovaně: stačilo, aby hodnota neměla formát, který plugin čekal. U Stripe to byl například tajný klíč s jinými znaky za prefixem než písmeny a číslicemi. Tooltip u záložky teď takový údaj pojmenuje. Plugin teď přijímá i `_` a `-` (dokumentace Stripe definuje jen prefix). Stav záložek, upozornění na Nástěnce i platby teď vycházejí z jednoho pravidla pro všechny brány.
- Upozornění „Není nastavená žádná platební brána“ zmizelo, i když byl vyplněný jen bankovní účet. Teď hlídá jen brány pro platbu kartou nebo bankovním tlačítkem.
- Seznam kampaní ukazoval ve sloupci Stav „Koncept“ i u publikované kampaně, protože četl vlastní pole kampaně s výchozí hodnotou „draft“. Takové kampaně zároveň nepřijímaly dary, takže Vybráno a Dary zůstávaly na 0. Migrace databáze 11 převede uloženou hodnotu „draft“ na „Přijímá dary“ u všech kampaní, i v koši. **Pozor:** publikované kampaně, které měly dosud „Koncept“, po aktualizaci začnou přijímat dary. Pokud to nechcete, nastavte jim Příjem darů na Pozastaveno nebo je převeďte na koncept.
- Záhlaví pluginu nezobrazovalo záložku **Kampaně**, protože ověřovalo oprávnění, které žádná role nemá. Záložka je teď mezi Nástěnkou a Dary a na stránkách kampaní (seznam i editor) je zvýrazněná.
- Štítek Testovací režim měl kvůli kolizi se staršími styly pluginu na všech stránkách kromě Kampaní jiný vzhled (šedý, bez zaoblení).

## [1.0.3] - 2026-12-06

### Added

- Nová administrace, část M11a: společné záhlaví se záložkami (Nástěnka, Kampaně, Dary, Dárci, Bankovní převody, Potvrzení, Reporty, Nastavení, Nástroje) na všech stránkách pluginu. Každý uživatel vidí jen záložky, které smí otevřít; Dary a Nastavení mají podzáložky.
- Nová Nástěnka:
  - výběr období (7 dní, 30 dní, 12 měsíců, vlastní rozsah);
  - dlaždice Celkem vybráno (se změnou proti předchozímu období), Počet darů, Aktivní měsíční dárci (MRR) a Nevyřízené a neúspěšné platby;
  - graf vybraných částek po dnech nebo měsících, ovladatelný klávesnicí a přepínatelný na tabulku;
  - tabulka nedávných darů se štítky stavu (ikona a text);
  - upozornění systému: testovací režim, chybějící nebo nebezpečná složka potvrzení (`DCZ_RECEIPTS_DIR`), zastaralé kopie šablon v motivu, nespárované bankovní pohyby, chybějící brána a další.
- Administrace pluginu má vlastní moderní vzhled nezávislý na vzhledu WordPressu: světlá plocha, karty se zaoblenými rohy, jedna značková barva a systémové písmo, bez externích fontů a cizích ikon. Všechny barvy textu splňují kontrast WCAG AA. Levé menu a horní lišta WordPressu zůstávají beze změny.
- Testy celého průchodu v prohlížeči (část M11d, Playwright) v CI na WordPressu s MySQL a ZIPem pluginu: záložky nastavení včetně klávesnice a neuložených změn, uložení bankovního účtu, odmítnutí špatného klíče Stripe, dar převodem jako návštěvník, seznamy darů, dárců a měsíčních darů, označení převodu jako zaplaceného a nástěnka. Na každé stránce se kontroluje přístupnost (axe-core, WCAG 2.1 A a AA). Snímky obrazovky v češtině jsou artefaktem běhu CI.

### Changed

- Data nástěnky poskytuje chráněná trasa REST `donate-cz/v1/admin/dashboard`, jen pro čtení. Vyžaduje oprávnění `dcz_view_donations` a platný nonce REST, takže ji nejde volat z jiných webů ani aplikačním heslem. Žádný nový veřejný endpoint nevznikl.
- Skripty nové administrace se sestavují přes `@wordpress/scripts` při stavbě balíčku a nejsou v repozitáři. Ve vydaném ZIPu jsou vždy (`assets/app/`), i s českým překladem (`languages/donate-cz-cs_CZ-dcz-admin-app.json`). Plugin dál podporuje WordPress 6.4.
- Seznam nejlepších kampaní z původního přehledu je teď jen v Reportech.
- Seznamy Dary, Měsíční dary a Dárci (část M11b) jsou v nové administraci:
  - vyhledávání, filtry, řazení kliknutím na záhlaví a stránkování bez načítání celé stránky;
  - filtry zůstávají v adrese, takže dosavadní odkazy, záložky v prohlížeči a tlačítko Zpět fungují dál;
  - export CSV zůstává stejný, jen pro uživatele s oprávněním exportovat;
  - zrušení měsíčního daru má potvrzovací krok přímo v řádku;
  - detail daru a detail dárce (vrácení platby, označení převodu jako zaplaceného, potvrzení, poznámky, sloučení, anonymizace) zůstávají beze změny funkcí, jen v novém vzhledu.
- Data seznamů poskytují chráněné trasy REST `admin/donations`, `admin/subscriptions` a `admin/donors`, jen pro čtení, s oprávněním `dcz_view_donations` a platným nonce REST. Zrušení měsíčního daru jde přes `POST admin/subscriptions/{id}/cancel`: vyžaduje `dcz_manage_donations`, nonce a výslovné potvrzení a zapisuje se do auditního logu. Dosavadní formulář `dcz_cancel_subscription` přes `admin-post.php` byl odstraněn.
- Stránky v PHP, které zatím nejsou v nové administraci (detaily, Bankovní převody, Potvrzení, Reporty, Nastavení, Nástroje), mají tabulky, tlačítka a pole v novém vzhledu.
- Nastavení je rozdělené do podzáložek (část M11c):
  - **Obecné** se záložkami Organizace, Formulář a Pokročilé;
  - **Platby** se záložkami Platební metody, Měsíční dary, Bankovní převod a párování a jednou záložkou pro každou bránu se štítkem Připraveno / Nenastaveno;
  - **E-maily** se záložkou Odesílatel a vzhled a jednou záložkou pro každou šablonu;
  - **Potvrzení** (nová stránka „Nastavení potvrzení“) a **Vzhled** beze změny;
  - **Bezpečnost** se záložkami Ochrana proti zneužití, Ochrana plateb a Soukromí a data.

  Každá stránka se ukládá jedním tlačítkem v liště, která zůstává vidět. Záložka s neuloženou změnou má tečku a záložka s chybně vyplněným polem se otevře sama. Adresa si pamatuje otevřenou záložku a po uložení se otevře znovu. Uložení jedné stránky nikdy nezmění nastavení jiné stránky. Adresy stránek zůstaly stejné.
- Stripe jde propojit jedním klíčem: v **Nastavení → Platby → Stripe** vložte tajný nebo omezený klíč a stiskněte **Propojit se Stripe**. Plugin klíč ověří, sám vytvoří webhook se správnými událostmi a uloží jeho podpisový klíč, takže webhook není potřeba zakládat ručně ani kopírovat `whsec_…`. Tlačítko **Odpojit** webhook smaže. Propojení i odpojení vyžaduje oprávnění spravovat nastavení a zapisuje se do auditního logu. Klíče se nikdy neposílají do prohlížeče ani do logu. Ruční nastavení zůstává.

### Fixed

- Třikrokový formulář (výchozí rozvržení) neposílal jméno, příjmení, e-mail ani další údaje z kroku „Vaše údaje“: při odeslání z kroku Platba je ten krok skrytý a skript skryté kroky vynechával. Server pak dar odmítl a dárce viděl chyby u vyplněných polí. Vynechávají se už jen pole vypnutá uvnitř kroku (např. adresa bez potvrzení). Chyba byla od verze 1.0.0; jednokrokové rozvržení se jí netýkalo. Hlídá ji nový test v prohlížeči.
- Upozornění nástěnky o ochraně složky potvrzení se ukládalo do mezipaměti už přeložené, takže ho uživatelé s jiným jazykem administrace viděli v jazyce toho, kdo kontrolu spustil první. Mezipaměť je teď zvlášť pro každý jazyk a odinstalace ji maže.
- Na PHP 8.1 měla zpráva pro příjemce u bankovního převodu (i v QR platbě) místo názvu kampaně a variabilního symbolu jen obecné „Dar“: regulární výraz ve zdrojovém kódu obsahoval doslovný nulový bajt, který PHP 8.1 ve vzoru nepodporuje (umí to až PHP 8.2). Bajty jsou teď zapsané escape sekvencemi a nový test hlídá, aby se doslovné řídicí znaky do kódu nevrátily.
- Administrace (nástěnka a seznamy) už nepřibaluje kopii JSX runtime z Reactu 18. Prvky vytváří přes React, který dodává WordPress, takže přechod WordPressu na novější React administraci nerozbije. Funguje dál i ve WordPressu 6.4.
- Hlavička pluginu už neobsahuje „Tested up to“; údaj je jen v `readme.txt`, aby se dvě kopie nerozcházely.
- CI: kontrola hlášení PHP filtruje jen hlášení z kódu pluginu (dříve ji spouštělo každé hlášení jádra WordPressu, protože cesta k pracovní složce obsahuje název repozitáře); kombinace WordPress 6.4 + PHP 8.4 se netestuje, protože jádro 6.4 PHP 8.4 nepodporuje; Plugin Check má pevnou verzi a vynechává jen zdokumentovaná pravidla adresáře WordPress.org.

## [1.0.2] - 2026-12-05

### Fixed

- Fatální chyba „Call to a member function using_index_permalinks() on null“ mohla dál nastat, když se platební brány nebo `PaymentProcessor` vytvořily dřív než v `init` (např. v administraci). Adresy webhooků, návratů a platebních odkazů se teď sestavují až při prvním použití a obrazovky administrace vznikají až v `admin_menu` nebo `admin_init`, ne při registraci. Nový statický test hlídá, že konstruktory, metody `register()` a továrny služeb nevolají `rest_url()`, `home_url()`, `admin_url()` ani další funkce závislé na `$wp_rewrite`.
- WordPress hlásil `invalid_schedule` pro úlohy `dcz_check_pending` a `dcz_fetch_bank`: vlastní intervaly `dcz_pending` (výchozí 10 minut) a `dcz_bank` (výchozí 15 minut) se registrovaly jen podmíněně. Filtr `cron_schedules` se teď přidává při každém požadavku hned po načtení pluginu.
- Když je plugin nainstalovaný dvakrát (např. i ve složce `_donate-cz`), druhá kopie se nenačte a nejde aktivovat; administrace ukáže upozornění místo varování o redefinici konstant.
- CI: kouřový test v každé kombinaci WordPressu, PHP a databáze načítá také stránku s dary, nastavení a `wp-cron.php`, kontroluje intervaly cronu a druhou kopii pluginu a selže na jakékoli fatální chybě, varování nebo notice z pluginu (WP_DEBUG).

## [1.0.1] - 2026-12-05

### Fixed

- Web se zapnutými trvalými odkazy (např. `/%postname%/`) po aktivaci pluginu spadl s fatální chybou „Call to a member function using_index_permalinks() on null“. Plugin sestavoval adresy REST API už při `plugins_loaded`, kdy WordPress ještě nemá `$wp_rewrite`. Háčky, trasy, shortcody a platební brány se teď registrují až v `init`; akce `dcz_loaded` proto nastává v `init` (priorita 0), ne v `plugins_loaded`.
- Na PHP 8.1 měly částky do 99 Kč za číslem navíc nezlomitelnou mezeru (např. „50  Kč“). Opraveno pro všechny verze PHP.
- CI: kontrola tabulek po aktivaci měla chybu ve skriptu a hlásila chybějící `wp_dcz_donors`, i když tabulky existovaly. Instalační úlohy teď také načítají úvodní stránku, stránku s formulářem, REST API a administraci se zapnutými trvalými odkazy.

## [1.0.0] - 2026-12-05

První stabilní vydání: dary jednorázové i měsíční přes Stripe, PayPal, GoPay, Comgate, ThePay, Pays, GP webpay, ČSOB a bankovní převod s QR platbou a párováním plateb, dárcovský portál, potvrzení o daru v PDF, reporty, ochrana proti card testingu a ověřené aktualizace z GitHubu. Postup aktualizace a zpětně nekompatibilní změny popisuje `docs/UPGRADE.md`, ruční bezpečnostní kontrolu před vydáním `docs/SECURITY-CHECKLIST.md`.

### Added

- Dokumentace k vydání 1.0 (milník M10, část 5): `docs/SECURITY-CHECKLIST.md` s mapou hrozeb na automatické testy, `docs/UPGRADE.md`, v `SECURITY.md` postup plánované výměny podpisového klíče a opravený postup při jeho úniku (přechodové vydání podepsané starým klíčem).
- Jádro pluginu (milník M1): jmenný prostor `DonateCZ\`, vlastní PSR-4 autoloader, kontejner služeb, kontrola požadavků při aktivaci (PHP 8.1, WordPress 6.4, rozšíření `openssl`, `json`, `mbstring`).
- Vlastní tabulky `dcz_donors`, `dcz_donations`, `dcz_subscriptions`, `dcz_events`, `dcz_receipts`, `dcz_bank_transactions`, `dcz_notes`, `dcz_log` a `dcz_audit_log` přes verzované migrace (`dcz_db_version`) se zámkem proti souběhu.
- Bezpečný režim: při selhání migrace plugin vypne nové funkce, zobrazí chybu a nabídne „Zopakovat aktualizaci databáze“.
- Hodnotový objekt `Money` (částky v haléřích, český formát `1 000 Kč`) a stavové automaty darů a předplatných.
- Nastavení (obecné údaje, platební režim test/ostrý, retence logů, smazání dat při odinstalaci, ladicí režim) a šifrované úložiště tajných údajů (libsodium, záložně OpenSSL AES-256-GCM; konstanty `DCZ_*` ve `wp-config.php` mají přednost).
- Provozní log a auditní log s automatickým maskováním tajných údajů, e-mailů a čísel karet.
- Oprávnění `dcz_*` pro administrátory a nová role „Správce darů“ (`dcz_manager`) bez přístupu k nastavení.
- Administrace: menu „Donate CZ“ s přehledem, nastavením a nástroji (stav systému, log).
- Rozhraní platebních bran (`GatewayInterface`) a testovací brána `MockGateway` (jen v ladicím režimu a nikdy v ostrém režimu).
- Kompletní český překlad (`languages/donate-cz-cs_CZ.po/.mo`) a nástroj `bin/i18n.php`.
- Kampaně (milník M2): typ obsahu „Kampaně“ s nastavením typu, stavu, cíle (částka, počet darů, počet dárců), termínu začátku a konce, limitů a předvolených částek, četnosti, vlastního účtu a stránky poděkování. V seznamu kampaní jsou sloupce Vybráno a Stav, akce „Duplikovat“ a hromadná změna stavu.
- Darovací formulář: shortcody `[donate_form]`, `[donate_progress]` a `[donate_button]` (tlačítko otevře formulář v modálním okně). Formulář může být vícekrokový nebo jednokrokový a nabízí volitelné věnování, vzkaz, anonymní dar, potvrzení pro odpočet z daní, pokrytí poplatku a souhlasy. Je přístupný z klávesnice i pro čtečky obrazovky, funguje na mobilu a správně se načte i v popupech page builderů.
- Ukazatel plnění kampaně s průběžnou aktualizací (cache 5 minut, po zaplacení se hned obnoví).
- Způsoby platby (karta, bankovní tlačítko, QR platba, PayPal, převod) s volbou brány, limity a poplatky v nastavení.
- REST API `donate-cz/v1` pro formulář: relace, vytvoření daru, stav daru, plnění kampaně a návrat z platební brány.
- Zpracování notifikací plateb: idempotentní (každá událost jen jednou), ověřuje částku, měnu, režim a bránu. Nové akce `dcz_donation_created`, `dcz_donation_status_changed` a `dcz_donation_paid`.
- Testovací platební stránka pro bránu `MockGateway` (simulace úspěšné a neúspěšné platby).
- Nastavení: výchozí kampaň, stránky poděkování, podmínek a zásad ochrany osobních údajů, rozvržení formuláře, texty souhlasů, ochrana proti zneužití a načítání skriptů na všech stránkách.
- Tabulka `dcz_rate_limits` (migrace databáze na verzi 2).
- Platby kartou přes Stripe (milník M3): jednorázové dary přes hostovanou stránku Stripe Checkout (Apple Pay a Google Pay podle nastavení účtu). Nastavení klíčů pro testovací i ostrý režim je v nové stránce „Platební brány“ s adresou webhooku ke zkopírování. Návod je v `docs/GATEWAYS.md`.
- Endpoint `POST /wp-json/donate-cz/v1/webhook/{brána}` pro notifikace plateb.
- Seznam darů v administraci s filtrováním podle stavu, režimu, kampaně a hledáním, s řazením a stránkováním. Detail daru ukazuje platební události.
- Refundace celé platby nebo její části z detailu daru. Vrácení provedená přímo ve Stripe se do pluginu propíšou. Nová akce `dcz_donation_refunded`.
- E-maily: poděkování dárci po zaplacení, oznámení o vrácení platby a upozornění správci na nový dar. Šablony s proměnnými (např. `{amount}`, `{campaign_title}`) a nastavení odesílatele jsou na stránce „E-maily“, kde je i odeslání testovacího e-mailu.
- Upozornění „Testovací režim“ ve formuláři pro správce a označení testovacích darů v seznamu.
- Migrace databáze na verzi 3 (sloupec `donation_id` v `dcz_events`).
- Měsíční dary (milník M4) přes Stripe (Stripe Billing), PayPal (Subscriptions) a GoPay (karta, opakování na vyžádání). Formulář nabízí měsíční dar jen u způsobů platby, které ho podporují. Platby jdou na stejný den v měsíci; v kratších měsících na poslední den.
- Každá měsíční platba je samostatný dar. Měsíční dar má stavy čeká, aktivní, po splatnosti, zrušený, vypršelý a dokončený.
- Upomínání (dunning): po neúspěšné platbě je měsíční dar „po splatnosti“. Dárce dostane e-mail s odkazem na platbu jinou kartou po každé neúspěšné platbě, správce jen po první. Opakování řídí brána (Stripe, PayPal); u GoPay plugin zkouší platbu znovu podle nastavení (výchozí po 3 dnech, nejvýše třikrát) a pak měsíční dar zruší. E-mail o zrušení obsahuje odkaz na obnovení.
- Platební brány PayPal (jednorázově Orders v2 s dokončením platby na serveru, měsíčně Subscriptions s plánem pro každou částku) a GoPay (karta, Apple Pay, Google Pay, bankovní tlačítka) s nastavením pro testovací i ostrý režim. Návod je v `docs/GATEWAYS.md`.
- Dárcovský portál: shortcode `[donate_portal]` a volba „Stránka dárcovského portálu“ v nastavení. Dárce se přihlásí jednorázovým odkazem z e-mailu, vidí své dary a měsíční dary a může je zrušit. Účet ve WordPressu nepotřebuje.
- Administrace „Měsíční dary“: seznam s filtrem podle stavu a zrušení měsíčního daru (s potvrzením, zapisuje se do auditního logu).
- E-maily k měsíčním darům: založení, přijatá platba, neúspěšná platba, zrušení (dárci i správci) a přihlašovací odkaz do portálu. Nové značky `{next_payment_date}`, `{manage_link}`, `{login_link}` a `{cancel_reason}`.
- Nové akce `dcz_subscription_activated`, `dcz_subscription_renewed`, `dcz_subscription_payment_failed`, `dcz_subscription_cancelled` a `dcz_subscription_completed`. Hodinová úloha WP-Cron `dcz_charge_renewals`.
- Tabulka `dcz_tokens` pro přihlašovací odkazy a relace portálu (migrace databáze na verzi 4).
- Odkaz pro správu měsíčního daru v e-mailech (platí 30 dní, každý e-mail má nový) otevře stránku jen pro tento dar: zrušení, změna částky, platba jinou kartou po neúspěšné platbě a obnovení zrušeného daru. Nový měsíční dar nahradí starý až po zaplacení. Změna částky ve Stripe a GoPay platí od další platby, v PayPalu se schvaluje jako nový měsíční dar. Nová akce `dcz_subscription_amount_changed`.
- Nastavení „Měsíční dary“: počet pokusů o platbu a rozestup mezi nimi.
- Stav systému hlídá hodinovou úlohu měsíčních plateb a upozorní na zpožděný WP-Cron. Návod na systémový cron je v `docs/GATEWAYS.md`.
- Měsíční částka přes PayPal se zaokrouhluje na celé desítky Kč a formulář to dárci předem ukáže. Přepsání ceny plánu PayPal je připravené, ale vypnuté do ověření v sandboxu (přepínač v **Nastavení → Měsíční dary**, výchozí vypnuto).
- Opakované „Zaplatit jinou kartou“ nebo „Obnovit“ do hodiny se stejnou částkou použije rozpracovanou platební stránku. Druhý zaplacený nový měsíční dar plugin sám zruší a pošle správci e-mail.
- Když brána odmítne zrušit nahrazený měsíční dar, plugin to zkusí ještě třikrát během 6 hodin. Pak pošle správci e-mail (nelze vypnout), zobrazí upozornění v administraci a dar v **Měsíční dary** označí „Vyžaduje zásah“. Měsíční dar GoPay zruší rovnou. Nová akce `dcz_subscription_needs_attention`.
- Platební brány GP webpay a Fio banka (platba kartou přes GP webpay, podpis RSA vlastním klíčem, stav a refundace přes WS API) a ČSOB (eAPI 1.9, stav, storno nezúčtované platby i celá a částečná refundace). Měsíční dary přes GP webpay a Fio fungují v režimu připomínky. U ČSOB je OneClick připravený, ale vypnutý do ověření (přepínač v **Nastavení → Měsíční dary**). Návod je v `docs/GATEWAYS.md`.
- Bankovní převod s QR platbou (milník M6): dar čeká na převod s unikátním variabilním symbolem, dárce vidí a e-mailem dostane číslo účtu, IBAN, VS, zprávu a QR platbu (SPAYD, vlastní generátor QR kódu bez externích služeb, v e-mailu jako PNG). Převod čísla účtu na IBAN s kontrolou modulo 11 a 97, vlastní účet kampaně, měsíční dar jako trvalý příkaz se stálým VS, připomínka po 7 dnech, nedokončení po 14 dnech a tlačítko „Označit jako zaplacený“ v detailu daru.
- Import bankovních výpisů GPC, camt.053 a CSV s mapováním sloupců, ruční řešení nespárovaných plateb (přiřazení, uznání jiné částky, vytvoření daru, ignorování), doplnění dárce k daru později, splátky trvalých příkazů s upozorněním po 7 dnech a zrušením po dvou vynechaných platbách a mazání údajů plátců po nastavené době (milník M6).
- Automatické párování bankovních převodů přes API Fio banky (milník M6): stahování příchozích pohybů každých 15 minut a tlačítkem „Stáhnout teď“ s dodržením limitu Fio jeden dotaz za 30 sekund, párování podle variabilního symbolu a částky, upozornění na jinou částku, ochrana proti dvojímu zpracování pohybu, šifrovaný token s upozorněním 14 a 3 dny před koncem platnosti a nová obrazovka **Donate CZ → Bankovní převody**.
- Platební brána ThePay (podle oficiální specifikace OpenAPI): karta a online bankovní převod s metodami načítanými z ThePay, notifikace s ověřením detailu platby, celá i částečná refundace a měsíční dary přes pravidelné předplatné, které strhává plugin. Návod včetně povolení IP adresy serveru a požadavku na přesné hodiny je v `docs/GATEWAYS.md`.
- Pole pro soukromé klíče na stránce bran: klíč se uloží šifrovaně, nebo se načte ze souboru (konstanta `DCZ_<NÁZEV>_FILE`). Stránka ukazuje jen otisk klíče.
- Potvrzení o daru, základ (milník M7): PDF s českou diakritikou (přibalený Dompdf s prefixem `DonateCZ\Vendor\` a písmo DejaVu Sans, bez načítání vzdálených zdrojů), jednotlivé potvrzení hned po zaplacení jednorázového daru, roční souhrnné potvrzení za kalendářní rok podle časového pásma webu jen z darů, které ještě nejsou na platném potvrzení, jedna číselná řada (výchozí `DAR-{YYYY}-{NNNN}`, každý rok od 1) bez mezer a duplicit i při souběhu, samostatná řada `TEST-` pro testovací dary, automatické storno při úplném vrácení a opravné potvrzení při částečném vrácení. Soubory jsou uložené mimo veřejné cesty s náhodnými názvy. Nová sekce nastavení „Potvrzení o daru“ s přepínačem „Příjemce je oprávněn k odpočtu“ (bez něj formulář potvrzení nenabízí) a upravitelnými texty. Migrace databáze na verzi 6.
- Potvrzení o daru, doručení (milník M7): e-mail s PDF v příloze hned po vystavení (nebo ručně při vypnutém automatickém odesílání), oznámení o stornu dárci (dostal-li potvrzení) i správci, opravné potvrzení s odkazem na nahrazené číslo. V dárcovském portálu seznam platných potvrzení se stažením (jen vlastní potvrzení, s přihlášením a CSRF tokenem, zapsáno do auditního logu) a volba „Posílat mi roční potvrzení“. Nová obrazovka **Donate CZ → Potvrzení**: seznam po letech, stažení, odeslání, storno s potvrzením, opravné potvrzení, odeslání neodeslaných a hromadné vystavení ročních potvrzení s průběhem. V detailu daru tlačítko „Vystavit potvrzení“. V lednu se roční potvrzení za předchozí rok vystavují a posílají samy po dávkách. Nové e-mailové šablony a značky `{receipt_number}`, `{receipt_year}`, `{receipt_link}`.
- Potvrzení o daru, doplnění podle rozhodnutí 4. 12. 2026 (milník M7): volitelné pole „Datum narození“ v údajích pro potvrzení (nastavení „Zjišťovat datum narození“, výchozí vypnuto), roční potvrzení od nastaveného dne v lednu (výchozí 10.), při ručním odesílání jednorázový e-mail a hláška v administraci, storno s povinným důvodem ze seznamu a krátkou poznámkou jen do auditního logu a nový řádek „Složka potvrzení“ ve Stavu systému, který skutečně vyzkouší, zda jdou soubory potvrzení stáhnout z webu, a varuje, když chybí konstanta `DCZ_RECEIPTS_DIR`.
- Dárci (milník M8, část 1): nová obrazovka **Donate CZ → Dárci** se seznamem (hledání, filtr podle stavu a štítku, řazení podle součtu a posledního daru) a detailem dárce (celková darovaná částka, první a poslední dar, dary, měsíční dary, potvrzení, poznámky). Údaje dárce lze upravit, přidat štítky a poznámky, sloučit duplicitního dárce (dary, měsíční dary, potvrzení a poznámky se přesunou, prázdné údaje se doplní) a dárce anonymizovat s potvrzením. Export CSV pro Excel (UTF-8 s BOM, středník) ze seznamu darů i dárců podle aktuálních filtrů, po dávkách a se zápisem do auditního logu.
- Ochrana osobních údajů (milník M8): anonymizace dárce podle rozhodnutí 4. 12. 2026. Údaje, které potvrzení nepotřebují, se smažou hned. Má-li dárce potvrzení, zůstanou jméno, adresa a e-mail do konce archivační lhůty (nastavení „Archivovat potvrzení o daru“, výchozí 10 let od konce roku vydání). Potvrzení se nikdy nemažou automaticky: po uplynutí lhůty Přehled a seznam Dárci upozorní správce a ten anonymizaci dokončí ručně (včetně snímků údajů na potvrzeních a smazání PDF). Volitelná automatická anonymizace neaktivních dárců (výchozí vypnuto). Napojení na nástroje WordPressu Export a Výmaz osobních údajů a návrh textu do zásad ochrany osobních údajů se seznamem zapnutých bran. Migrace databáze na verzi 7.
- Přehled a reporty (milník M8, část 2): **Donate CZ → Přehled** ukazuje příjmy dnes, tento týden, měsíc a rok, průměrný dar, MRR a počet aktivních měsíčních darů, převody čekající na platbu, nespárované bankovní pohyby, nejúspěšnější kampaně, poslední dary a upozornění (chybí název organizace nebo platební brána, token banky, neúspěšné platby za 7 dní). Nová obrazovka **Donate CZ → Reporty** s obdobím (dnes, týden, měsíc, 30 dní, rok, vlastní) a srovnáním s předchozím obdobím: příjmy, počet darů, průměr, medián, jednorázové a opakované příjmy, MRR, odchod měsíčních dárců, dokončení formuláře, noví a vracející se dárci, průměrná celková hodnota dárce, graf příjmů v čase (vlastní SVG bez knihoven, přístupný z klávesnice, s tabulkou), příjmy podle kampaně, brány, způsobu platby, zdrojové stránky a UTM, největší dárci a neúspěšné platby podle příčiny. Každou tabulku lze exportovat do CSV. Výsledky se ukládají do cache na hodinu a obnoví se při každé změně daru. Volitelný widget na nástěnce WordPressu (výchozí zapnuto). Migrace databáze na verzi 8 (index pro reporty).
- Důvod neúspěšné platby (OPEN-QUESTIONS 117): u každého neúspěšného daru se ukládá krátký kód od brány (např. `gopay_canceled`, `csob_status_6`) a očištěná zpráva bez údajů o kartě a osobních údajů. Report dělí neúspěšné platby i podle důvodu a detail daru důvod zobrazuje.
- Historie stavů měsíčních darů (OPEN-QUESTIONS 118): každá změna stavu se zapíše do `dcz_events` a do auditního logu, aby šly odchody dárců později počítat přesně. Report vysvětluje, jak se počítají vrácené platby.
- Index na příjmení dárce pro rychlejší hledání. Migrace databáze na verzi 9.
- Další shortcody (milník M8, část 3):
  - `[donate_campaign]`: karta kampaně s obrázkem, shrnutím, plněním a tlačítkem, formulářem nebo odkazem.
  - `[donate_campaigns]`: mřížka kampaní s filtrem podle typu a stavu a s řazením.
  - `[donate_donors]`: poslední dárci jako „Jana N.“ nebo název firmy. Anonymní a anonymizovaní dárci jsou „Anonymní dárce“. Částky jsou ve výchozím stavu skryté.
  - `[donate_stats]`: jeden údaj kampaně.
  - `[donate_share]`: sdílení prostými odkazy bez skriptů třetích stran, kopírování odkazu a sdílení přes prohlížeč.
  - `[donate_thankyou]`: výsledek daru na stránce poděkování, u převodu s platebními údaji a QR platbou.
- Bloky Gutenbergu pro všechny shortcody kromě portálu. Jsou dynamické, bez build kroku, a v editoru ukazují náhled bez možnosti platby.
- Vzhled (milník M8, část 4): nová obrazovka **Donate CZ → Vzhled** s pojmenovanými předvolbami. Nastavuje se hlavní a vedlejší barva, barvy textu, pozadí, okrajů, chyb a úspěchu, zaoblení, stíny, velikost a rodina písma, šířka formuláře, styl a velikost tlačítek, vzhled předvolených částek (dlaždice, oblé štítky, seznam), kroků (číslované, pruh, skryté), rozestupy, karty kampaní a ukazatel průběhu (výška, animace). Předvolba „Výchozí“ platí všude, ostatní přes atribut `theme="id"` u shortcodů nebo volbu „Předvolba vzhledu“ v blocích. Výstupem je jen několik proměnných CSS bez generovaných souborů.
- Živý náhled skutečného formuláře v šířce mobilu, tabletu a počítače. Změny se v náhledu projeví hned, ještě před uložením. Náhled nelze odeslat.
- Tmavý režim: tmavé barvy platí uvnitř prvku s třídou `dcz-dark`, volitelně i podle nastavení systému návštěvníka.
- Pole „Vlastní CSS“ s upozorněním; měnit ho smí jen uživatel s oprávněním upravovat CSS webu.
- Šablony výstupu v `templates/` (karta kampaně, seznam dárců, sdílení, poděkování). Motiv je může přepsat kopií v `{motiv}/donate-cz/`. Každý výstup má filtr `dcz_template_*` a akce `dcz_template_before_*` a `dcz_template_after_*`.
- Vzhled e-mailů: logo, zvýrazňující barva, barva pozadí a text v patičce. Náhled e-mailu se ukázkovými údaji v prohlížeči (bez odeslání).
- Vícejazyčné weby (milník M9, část 1): podpora Polylangu a WPML. Kampaně lze přeložit; všechny překlady sdílejí nastavení, cíl a vybranou částku původní kampaně, takže se součty a přehledy nedělí podle jazyka. Název, popis, perex a obrázek se berou z překladu v jazyce stránky.
- Texty zadané v nastavení (souhlasy, informace k potvrzení o daru, upravené předměty a texty e-mailů, text v patičce e-mailu) se registrují k překladu: v Polylangu v **Jazyky → Překlady řetězců**, ve WPML v **String Translation**, vždy ve skupině „Donate CZ“. Stránky poděkování, portálu, podmínek a ochrany osobních údajů se nahradí jejich překladem.
- Jazyk dárce: formulář posílá jazyk stránky, plugin ho přijme jen tehdy, když ho web skutečně má, a uloží ho k daru. E-maily dárci (poděkování, platební údaje k převodu, připomínky, měsíční dary, vrácení peněz) chodí v tomto jazyce, e-maily správci v jazyce webu.
- Název role „Správce darů“ se v seznamu uživatelů zobrazuje přeložený (bod 21 v OPEN-QUESTIONS).
- Soubor `wpml-config.xml`: kampaně jsou ve WPML přeložitelné a jejich nastavení se do překladu kopíruje.
- Minifikované skripty a styly (milník M9, část 2): plugin načítá soubory `*.min.js` a `*.min.css`, při zapnutém `SCRIPT_DEBUG` čitelné zdrojové soubory. Vytváří je `npm run build` (esbuild), CI kontroluje, že odpovídají zdrojům.
- Uložené souhrny dárců: „celkem darováno“, počet darů a datum prvního a posledního daru se přepočítají při každé platbě, vrácení peněz a sloučení dárců. Seznam dárců je proto rychlý i při velkém počtu darů a řadí podle uložených hodnot.
- Přihlášení do portálu kódem (milník M9, část 3): e-mail s odkazem obsahuje i šestimístný kód, který jde zadat na stránce portálu. Kód platí 30 minut a jen jednou, je vázaný na e-mailovou adresu a po pěti chybných pokusech přestane platit. Nová značka `{login_code}`.
- Upozornění „Vytvořit stránky“: dokud není nastavená stránka poděkování nebo portálu, správce vidí tlačítko, které chybějící stránky se shortcody založí a nastaví. Plugin sám žádné stránky nezakládá.
- Multisite: nový web v síti s aktivním pluginem se nainstaluje hned po založení, smazání webu odstraní i jeho tabulky pluginu.
- Doplnění údajů firmy z ARES (milník M9, část 4): po zadání platného IČO formulář vyplní prázdný název firmy a adresu z veřejného registru ARES. Ve výchozím stavu vypnuto, zapíná se v nastavení potvrzení o daru. Dotaz jde ze serveru jen na pevnou adresu ARES, s omezením počtu dotazů a s jednodenní mezipamětí.
- Ochrana proti card testingu (milník M10, část 1): nová obrazovka Donate CZ → Ochrana plateb s nouzovým vypínačem plateb kartou, automatickým pozastavením po nastaveném počtu neúspěšných plateb kartou za hodinu (výchozí 20) a seznamem blokovaných e-mailových domén. Při podezřelé aktivitě (3 neúspěšné platby kartou z jedné IP adresy nebo 10 na celém webu za hodinu, případně 5 různých e-mailů z jedné IP adresy) formulář vyžádá ověření Cloudflare Turnstile; bez klíčů se nové platby na hodinu odmítnou. Všechny tři prahy jdou změnit na obrazovce Ochrana plateb. Správce dostane bezpečnostní upozornění e-mailem nejvýše jednou za hodinu. Počítají se jen ostré platby.
- Bezpečný režim s frontou webhooků (milník M10, část 2): když selže aktualizace databáze, platební notifikace se dál ověřují a ukládají do fronty a po opravě se zpracují, takže se žádná platba neztratí. Správce dostane e-mail.
- Opakované odeslání e-mailů (milník M10, část 2): e-mail, který se nepodařilo odeslat, se zkusí znovu po 5 minutách, 30 minutách, 2, 6 a 24 hodinách.
- Ověřený updater z GitHub Releases (milník M10, část 3): před instalací se ověří kontrolní součet SHA-256 a podpis Ed25519 balíčku veřejným klíčem v pluginu; při neshodě se aktualizace zruší s jasnou chybou. Beta kanál (Nastavení → Pokročilé), mezipaměť na 12 hodin s podmíněnými dotazy (ETag) a respektováním limitu GitHub API, vypnutí konstantou `DCZ_DISABLE_UPDATER` nebo v nastavení, soukromý repozitář s tokenem v konstantě `DCZ_GITHUB_TOKEN` (posílá se jen na api.github.com). Nová hlavní verze se neinstaluje automaticky; vydání se sekcí „Security“ v poznámkách zobrazí výrazné upozornění.
- Audit log a upozornění správci (milník M10, část 4): do auditního logu se nově zapisuje přihlášení do portálu, změny rolí uživatelů a notifikace, které neprošly ověřením (nejvýše jedna za 10 minut na bránu). Správce dostane e-mail, když uživatel získá roli se správou darů nebo webu, když se změní přístupové údaje brány a když přijde mnoho neplatných notifikací. Stav systému ukazuje zastaralé kopie šablon v motivu, čekající notifikace z bezpečného režimu a e-maily čekající na opakované odeslání.
- Bezpečnostní testy (milník M10, část 4): průchod všemi REST trasami a akcemi administrace pro role anonym, dárce, editor a správce; fuzz testy veřejných endpointů (špatné typy, extrémní délky, Unicode, pole místo hodnoty); kontrola, že tajné klíče nejsou v logu, uložených datech, frontách ani odpovědích; síťová volání jen přes HTTPS bez přesměrování a bez privátních adres.
- Dokumentace (milník M9, část 5): kontrolní seznam pro ruční ověření v page builderech, s Polylangem/WPML a na síti webů (`docs/BUILDER-CHECKLIST.md`), rozšířený `readme.txt` (funkce, instalace, časté dotazy, externí služby, soukromí) a aktualizovaný `README.md`.
- Test hlídá velikost skriptu a stylu formuláře (24 kB a 16 kB po minifikaci).

### Changed

- Zdrojové texty pluginu jsou anglicky, čeština se dodává jako překlad `cs_CZ`.
- Updater z 0.1.x přesunut do `DonateCZ\Updates\GitHubUpdater` (chování beze změny; ověřování podpisu přijde v M10).
- Odinstalace ve výchozím stavu zachová data; vše se smaže jen při zapnuté volbě „Smazat všechna data při odinstalaci“.

### Removed

- Starší třídy `Donate_Cz`, `Donate_Cz_Updater` a konstanty `DONATE_CZ_*`.

### Security

- Vydání musí být podepsané: `release.yml` bez podpisového klíče skončí chybou a podpis ověří proti veřejnému klíči v pluginu (`bin/verify-release.php`).
- Akce administrace (vrácení platby, ruční označení platby, doplnění dárce, zrušení měsíčního daru) nejdřív ověří oprávnění a teprve potom hledají záznam, takže uživatel bez oprávnění nezjistí, která ID darů existují.
- Updater komunikuje jen s hostiteli, které stažení vydání `novlib/Donate-cz` potřebuje (`api.github.com` a hostitelé, na které přesměruje), a jen přes HTTPS.
- Parametr poslaný jako pole (např. `?donation[]=x`) se u návratu z brány a u stavových dotazů čte jako prázdný místo varování PHP.
- Tajné údaje jsou uložené šifrovaně a v administraci jen maskované; prázdné pole uložený údaj nepřepíše.
- IP adresy se ukládají jen jako hash se solí; ve výchozím stavu se věří jen `REMOTE_ADDR`.
- Administrátorské akce ověřují nonce i oprávnění; změny nastavení se zapisují do auditního logu (bez hodnot).
- Export CSV brání spuštění vzorců v tabulkovém procesoru (buňky začínající `=`, `+`, `-`, `@`, tabulátorem nebo CR dostanou apostrof); vyžaduje oprávnění `dcz_export` a nonce. Úpravy, slučování a anonymizace dárců vyžadují `dcz_manage_donors`, nonce a dárce adresují jen veřejným ID; auditní log zapisuje jen názvy změněných polí, ne osobní údaje.
- Formulář je bezpečný pro cache stránek: HTML neobsahuje nonce ani token, krátkodobý podepsaný token se načítá přes REST.
- Ochrana proti botům a zneužití: skryté pole (honeypot), minimální doba vyplnění a limity pokusů na IP adresu, zařízení, e-mail a celý web. Výchozí minimální platba kartou 100 Kč brání testování kradených karet.
- Server sám přepočítává částky a limity a kontroluje kampaň i způsob platby. Hodnotám z prohlížeče se nevěří.
- Stav daru se mění jen ověřenou notifikací nebo dotazem na bránu, nikdy z parametrů návratové adresy.
- Přesměrování po platbě jen na vlastní web (nebo hostitele z filtru `allowed_redirect_hosts`).
- Veřejný endpoint stavu daru nevrací osobní údaje; dary se v URL identifikují jen náhodným UUID.
- Volitelná důvěryhodná hlavička s IP adresou pro weby za Cloudflare nebo reverzní proxy (výchozí stav vypnuto).
- Notifikace GoPay nejsou podepsané, proto plugin stav každé platby ověří dotazem na GoPay a platby jiného e-shopu odmítne. Notifikace PayPalu ověřuje dotazem u PayPalu s nezměněným tělem zprávy.
- Měsíční platbu strhávanou pluginem (GoPay) nejdřív uloží jako dar a teprve potom ji spustí. Dokud předchozí platba nemá výsledek, další nespustí. Tím je vyloučené dvojí stržení za stejný měsíc.
- Portál: přihlašovací odkaz platí 30 minut a jen jednou, v databázi je jen jeho hash. Na žádost o odkaz plugin odpoví vždy stejně, bez ohledu na to, zda e-mail zná, a počet žádostí je omezený na IP adresu i na e-mail. Cookie relace je HttpOnly, Secure a SameSite=Lax. Formuláře portálu jsou chráněné proti CSRF a dárce může měnit jen své vlastní měsíční dary.
- Odkaz pro správu měsíčního daru v e-mailech je podepsaný (HMAC) a platí 30 dní. Nikoho nepřihlašuje do portálu, nezobrazuje osobní údaje a povolí jen akce s jedním měsíčním darem. Ty jsou omezené počtem pokusů a chráněné podpisem i proti CSRF.
- Notifikace Stripe se přijímají jen s platným podpisem a čerstvým časovým razítkem. Opakované neplatné pokusy z jedné IP se blokují. Částka, měna, režim i ID platby se porovnávají s darem na serveru.
- Souběžné notifikace k jednomu daru se zpracují postupně (zámek v databázi). Chyba při zpracování vrátí bráně kód 500, aby notifikaci zopakovala.
- Komunikace se Stripe jen přes HTTPS bez přesměrování. Přesměrování dárce jen na `checkout.stripe.com`. Chybové zprávy Stripe se do logu ani k dárci nedostanou s tajnými údaji.
- E-maily: hodnoty od dárců se escapují, hlavičky (předmět, odesílatel, příjemce) nelze rozšířit o další řádky ani příjemce. E-mail se posílá jen po ověřené platbě, nikdy přímo z formuláře.
- Odpovědi GP webpay a ČSOB se přijímají jen s platným podpisem RSA (veřejné klíče ČSOB jsou součástí pluginu). Návrat dárce jen určí dar, stav potvrdí vždy dotaz na bránu. XML odpovědi GP webpay se čtou bez DTD a externích entit (ochrana proti XXE) a s limitem velikosti.
- Refundace vyžaduje oprávnění `dcz_refund`, nonce a výslovné potvrzení a zapisuje se do auditního logu. Změny klíčů bran se do auditního logu zapisují bez hodnot.

## [0.1.3] - 2026-12-02

### Added

- Testovací vydání pro ověření aktualizátoru.
- Skripty `bin/check-version.php` (kontrola shody verzí) a `bin/bump-version.php` (změna verze na všech místech najednou).
- Skript `bin/build-zip.php` pro sestavení produkčního ZIPu podle `.distignore`.
- Skript `bin/make-signing-key.php` a `bin/sign-release.php` pro podpis vydání klíčem Ed25519.
- Workflow `ci.yml` (lint, phpcs, phpstan, PHPUnit, kontrola verzí, sestavení ZIPu, instalace a aktivace v čistém WordPressu, Plugin Check) a `security.yml` (gitleaks, composer/npm audit, Psalm taint analýza, CodeQL, Dependency Review).
- Pre-commit kontrola tajemství (`.githooks/pre-commit` s gitleaks).
- Soubory repozitáře: `LICENSE`, `SECURITY.md`, `CONTRIBUTING.md`, `docs/GITHUB-SETUP.md`, `readme.txt`, šablony issues a PR, `dependabot.yml`, `CODEOWNERS`.
- Konstanty `DCZ_VERSION`, `DCZ_FILE`, `DCZ_PATH`, `DCZ_URL` (původní `DONATE_CZ_*` zůstávají jako aliasy).

### Changed

- Minimální verze PHP zvýšena na 8.1, minimální verze WordPressu je 6.4.
- Název pluginu v hlavičce je „Donate CZ“, licence GPL-2.0-or-later.
- `release.yml`: akce připnuté na SHA, oprávnění k zápisu jen v jobu vydání, ZIP se sestavuje skriptem `bin/build-zip.php`, k vydání se přikládá `donate-cz-X.Y.Z.zip`, `.sha256`, volitelně `.sig` a build provenance. Soubor `donate-cz.zip` se přikládá dál kvůli updateru ve verzích 0.1.x.

### Security

- Všechny GitHub Actions jsou připnuté na SHA commitu, výchozí oprávnění workflow jsou jen pro čtení.

## [0.1.2] - 2026-12-02

### Changed

- Příprava vydání 0.1.2.

## [0.1.1] - 2026-12-02

### Added

- Aktualizace pluginu z GitHub Releases.

## [0.1.0] - 2026-12-02

### Added

- Základní struktura WordPress pluginu.
- Workflow pro vydání přes GitHub Releases.

[Unreleased]: https://github.com/novlib/Donate-cz/compare/v1.0.8...HEAD
[1.0.8]: https://github.com/novlib/Donate-cz/compare/v1.0.7...v1.0.8
[1.0.7]: https://github.com/novlib/Donate-cz/compare/v1.0.6...v1.0.7
[1.0.6]: https://github.com/novlib/Donate-cz/compare/v1.0.5...v1.0.6
[1.0.5]: https://github.com/novlib/Donate-cz/compare/v1.0.4...v1.0.5
[1.0.4]: https://github.com/novlib/Donate-cz/compare/v1.0.3...v1.0.4
[1.0.3]: https://github.com/novlib/Donate-cz/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/novlib/Donate-cz/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/novlib/Donate-cz/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/novlib/Donate-cz/compare/v0.1.3...v1.0.0
[0.1.3]: https://github.com/novlib/Donate-cz/compare/v0.1.2...v0.1.3
[0.1.2]: https://github.com/novlib/Donate-cz/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/novlib/Donate-cz/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/novlib/Donate-cz/releases/tag/v0.1.0
