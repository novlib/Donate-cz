# Ověření importu bankovních výpisů

Tento postup slouží k ověření bodů **95 a 96** v [`OPEN-QUESTIONS.md`](OPEN-QUESTIONS.md):

- kódování GPC;
- umístění VS, SS a KS v camt.053;
- API Fio se skutečným tokenem.

Body zůstávají **OVĚŘIT**, dokud neprojdou všechny kontroly níže alespoň u jedné banky pro každý formát.

> **Do repozitáře nikdy nedávejte skutečný výpis**, ani jeho část, ani „jen na chvíli“. Skutečné výpisy patří jen do složky `private-statements/` v kořeni projektu. Ta je v `.gitignore` a neodchází z vašeho počítače. Do repozitáře smí jen **syntetické** soubory podle kapitoly 4. Kontroluje to test `BankFixturesTest`.

## 1. Příprava

1. Testovací web (ne produkční) s pluginem a nastaveným bankovním účtem.
2. Několik testovacích darů bankovním převodem, každý s jiným VS a částkou. Poznamenejte si VS a částky.
3. Ze svého účtu (nebo od kolegy z jiné banky) pošlete na účet organizace testovací platby:

   | # | Částka | VS | Zpráva pro příjemce | Účel |
   |---|---|---|---|---|
   | 1 | přesně podle daru | VS daru | `Dar strecha` | běžné spárování |
   | 2 | přesně podle daru | VS daru s úvodními nulami (`0001234567`) | `Příliš žluťoučký kůň` | úvodní nuly, diakritika |
   | 3 | o 1 Kč jiná | VS daru | — | jiná částka |
   | 4 | libovolná s haléři (např. `123,45`) | žádný | `Bez symbolu; s „uvozovkami“` | haléře, bez VS, oddělovač CSV ve zprávě |
   | 5 | libovolná | VS + SS `77` + KS `0308` | — | SS a KS |
   | 6 | stejná jako #4 | žádný | stejná jako #4 | dvě stejné platby v jednom dni |

4. Počkejte, až jsou platby **zaúčtované**, ne jen „čekající“.

## 2. Export výpisu podle banky

Cesty v menu internetového bankovnictví se mění, proto je zde neuvádíme odhadem. Při ověření doplňte skutečnou cestu a datum do tabulky v kapitole 5.

U každé banky exportujte **stejné období** (den testovacích plateb ± 1 den) ve všech formátech, které banka nabízí:

| Formát | Co zvolit při exportu | Typická přípona |
|---|---|---|
| **GPC (ABO)** | „GPC“, „ABO“ nebo „elektronický výpis pro účetnictví“; jen jeden účet | `.gpc`, `.abo`, `.txt` |
| **camt.053** | „XML ISO 20022“, „camt.053“ nebo „SEPA XML výpis“; zaznamenejte nabízenou verzi (`001.02`, `001.08` …) | `.xml` |
| **CSV** | „CSV“ nebo „export pohybů“; pokud jde zvolit, oddělovač `;` a kódování UTF-8; zaznamenejte, co banka zvolila sama | `.csv` |

Banky k ověření (formáty, které banka nabízí, také ověřte):

- **Fio banka:** navíc API (kapitola 3).
- **ČSOB**
- **Komerční banka**
- **Česká spořitelna**
- **Raiffeisenbank**
- **MONETA Money Bank**
- **mBank**
- **Air Bank**
- **UniCredit Bank**

Soubor uložte do `private-statements/<banka>/` a jinam ho nekopírujte.

## 3. API Fio se skutečným tokenem

1. V internetovém bankovnictví Fio vytvořte token **jen pro čtení**. Do pluginu ho vložte až 5 minut po autorizaci.
2. **Donate CZ → Bankovní převody → Stáhnout teď.** Zkontrolujte, že se testovací platby objevily, podle kapitoly 4.1.
3. Klikněte znovu do 30 sekund. Musí se zobrazit hláška o limitu a Fio nesmí dostat dotaz (log pluginu neobsahuje nový dotaz).
4. Bez nových plateb: stažení skončí „Žádné nové příchozí platby“.
5. Token ve Fio zneplatněte a stáhněte znovu. Musí se objevit trvalé upozornění „Fio odmítá bankovní token“.
6. Zkontrolujte, že token není v logu (**Donate CZ → Nástroje → Log**), v auditu ani ve zprávách o chybách.
7. Do tabulky v kapitole 5 zapište formát data, který Fio poslalo ve sloupci `column0` (milisekundy, nebo `rrrr-mm-dd+GMT`). Pro tento krok si zapněte ladicí log.

## 4. Co zkontrolovat

### 4.1 V pluginu

Soubor naimportujte v **Donate CZ → Bankovní převody → Import bankovního výpisu**, u CSV s nastavenými sloupci. U každé testovací platby porovnejte řádek v seznamu pohybů s internetovým bankovnictvím:

- [ ] **Datum:** odpovídá datu **zaúčtování**, ne datu valuty ani splatnosti. U GPC zapište, které datum banka do pole 123–128 dává.
- [ ] **Částka:** přesně včetně haléřů (platba #4). Žádná odchozí platba se neimportovala.
- [ ] **Měna:** CZK (u devizového účtu správná měna).
- [ ] **VS:** bez úvodních nul (platba #2), u camt.053 i při VS jen ve zprávě. Zapište, kde ho banka v XML uvádí (`EndToEndId`, `CdtrRefInf/Ref`, jinde).
- [ ] **SS a KS:** platba #5. Zapište umístění v XML.
- [ ] **Zpráva pro příjemce:** celá, bez rozbitých znaků, se středníkem a uvozovkami (platba #4).
- [ ] **Diakritika:** `Příliš žluťoučký kůň` (platba #2) i jméno plátce. U GPC a CSV zapište kódování souboru: Windows-1250, UTF-8, nebo jiné (CP852?).
- [ ] **Účet plátce:** předčíslí, číslo a kód banky ve správném pořadí. Seznam ho ukazuje zkráceně (`…3333/0800`).
- [ ] **Spárování:** #1 a #2 spárované, #3 „jiná částka“, #4 až #6 nespárované.
- [ ] **Dvě stejné platby** (#4 a #6) jsou dva pohyby.
- [ ] **Opakovaný import** stejného souboru: vše „už známé“, žádný nový pohyb ani e-mail.
- [ ] **Překryv:** import výpisu za delší období, který obsahuje i původní den. Původní platby jsou „už známé“.
- [ ] **Storno:** pokud banka vrátí platbu, storno se neimportuje jako příjem.

### 4.2 V souboru

- [ ] GPC: každý řádek má 128 znaků + CR LF. Zapište, zda banka posílá i jiné záznamy než `074`/`075` (např. `076`, `078`, `079` se zprávou).
- [ ] camt.053: jmenný prostor (`urn:iso:std:iso:20022:tech:xsd:camt.053.001.xx`), zda má `Ntry` více `TxDtls` (hromadné připsání), co obsahuje `AcctSvcrRef`.
- [ ] CSV: řádky hlavičky, formát data a částky, oddělovač, kódování.

## 5. Výsledky

Vyplňujte po každém ověření. Bod 95 nebo 96 přepněte na ROZHODNUTO teprve po úspěšném ověření.

| Banka | Formát (verze) | Cesta v bankovnictví | Kódování | Datum v souboru | Umístění VS / SS / KS | Výsledek kontrol 4.1 | Ověřil, datum |
|---|---|---|---|---|---|---|---|
| Fio | API | — | UTF-8 (JSON) | | sloupce 5 / 6 / 4 | | |
| Fio | GPC | | | | | | |
| Fio | camt.053 | | | | | | |
| … | | | | | | | |

Zjištěné odchylky (např. prohozené předčíslí, VS jinde než ve `EndToEndId`) zapište jako nový bod do `OPEN-QUESTIONS.md` a opravu udělejte se syntetickým souborem podle kapitoly 6.

## 6. Anonymizace: ze skutečného výpisu syntetický soubor

Syntetický soubor má **stejnou strukturu** jako skutečný výpis (pořadí polí, délky, kódování, prvky XML), ale **žádné skutečné údaje**. Nejbezpečnější je soubor nepřepisovat, ale **napsat znovu** podle skutečného výpisu jako předlohy, tak jak to dělají testy (`StatementImportTest::gpc_item()`, `::camt()`). Testy proto soubory nepotřebují vůbec.

Pokud je soubor jako fixture opravdu nutný:

1. Pracujte s **kopií** ve `private-statements/`. Originál smažte, jakmile ho nepotřebujete.
2. Nahraďte **všechny** osobní a identifikační údaje:

   | Údaj | Nahradit čím |
   |---|---|
   | Náš účet, IBAN, BIC | testovací účet `2000145399/2010` (IBAN `CZ9320100000002000145399`) |
   | Účet a IBAN plátce | `19-2000145399/0800` (IBAN `CZ6508000000192000145399`) nebo jiný výmysl, který projde kontrolou mod 11 |
   | Jméno plátce, adresa | `Jana Nováková`, `Pavel Novák` (zachovat diakritiku, pokud se testuje) |
   | Zpráva pro příjemce | vymyšlený text stejné délky |
   | VS, SS, KS | vymyšlená čísla (VS testovacích darů) |
   | Částky | vymyšlené částky |
   | ID pohybů, `AcctSvcrRef`, `MsgId`, číslo výpisu, číslo dokladu | vymyšlená čísla stejné délky |
   | Zůstatky, obraty (GPC `074`, camt `Bal`, `TxsSummry`) | nuly nebo vymyšlené částky |
   | Název účtu, majitel, adresa banky v hlavičce | `SPOLEK` / `Test` |
   | Data | posunout do budoucnosti nebo na pevné datum (např. 24. 12. 2026) |

3. **GPC:** pevné pozice. Každou hodnotu nahraďte řetězcem **stejné délky**, doplněným nulami zleva (čísla) nebo mezerami zprava (texty). Soubor ukládejte ve **stejném kódování** a s **CR LF**, editorem, který kódování nemění. Kontrola: každý řádek má 128 znaků.
4. **camt.053:** projděte všechny prvky, nejen pohyby: `GrpHdr`, `Acct/Ownr`, `Svcr`, `RltdPties` (včetně `Cdtr`, `UltmtDbtr`, `PstlAdr`), `RmtInf`, `AddtlNtryInf`, `AddtlTxInf`.
5. **CSV:** všechny sloupce, i ty, které plugin nečte.
6. Na první řádek (GPC: do názvu účtu v `074`, CSV: komentář nebo první buňka, XML: komentář `<!-- DCZ-SYNTHETIC -->`) dejte značku **`DCZ-SYNTHETIC`**. Bez ní test `BankFixturesTest` soubor odmítne.
7. Uložte do `tests/fixtures/bank/<banka>-<formát>.<přípona>`.
8. Kontrola před commitem:
   - [ ] `git diff --cached` neobsahuje žádné skutečné jméno, účet, IBAN, adresu ani zprávu (zkontrolujte ručně, nástroje to nepoznají);
   - [ ] soubor projde importem v testu a dá stejné výsledky jako skutečný výpis;
   - [ ] `composer check` (včetně `BankFixturesTest`) prošel.

Pokud si nejste jistí, že je soubor úplně anonymní, **necommitujte ho** a napište syntetický soubor ručně.
