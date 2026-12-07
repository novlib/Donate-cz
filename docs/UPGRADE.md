# Aktualizace pluginu Donate CZ

Postup aktualizace a seznam zpětně nekompatibilních změn (kap. 22 zadání). Podrobný seznam změn je v `CHANGELOG.md`.

## Jak plugin aktualizovat

1. **Zálohujte** databázi (včetně tabulek `wp_dcz_*`) a složku `wp-content/uploads/donate-cz/private/`.
2. Aktualizujte v administraci WordPressu (Pluginy → Aktualizovat). Plugin stahuje vydání z GitHub Releases a před instalací ověří kontrolní součet SHA-256 a podpis Ed25519. Balíček bez platného podpisu odmítne.
3. Po aktualizaci otevřete **Donate CZ → Nástroje → Stav systému** a zkontrolujte:
   - „Schéma databáze“ je OK (migrace proběhly),
   - „Bezpečný režim“ je vypnutý,
   - „Kopie šablon v motivu“ nehlásí zastaralé kopie.

### Kdy WordPress novou verzi nabídne

- Plugin se GitHubu ptá nejvýš jednou za 12 hodin. Pamatuje si odpověď a další dotaz posílá jako podmíněný (`If-None-Match`), takže neubírá z limitu GitHubu.
- Nové vydání se proto může objevit až o 12 hodin později. Hned ho zjistí:
  - **Nástěnka → Aktualizace → Zkontrolovat znovu**;
  - **Donate CZ → Nástroje → Stav systému → Zkontrolovat aktualizace teď**. Tlačítko navíc stáhne nejnovější balíček a ověří SHA-256 a podpis, nic ale neinstaluje.
- Když GitHub ohlásí překročení limitu dotazů, plugin se do času, který GitHub uvede, neptá vůbec, ani na tlačítko.
- Řádek **Aktualizace** ve Stavu systému ukazuje:
  - čas poslední kontroly,
  - nalezenou verzi,
  - výsledek posledního ověření podpisu,
  - poslední chybu.

  Například token `DCZ_GITHUB_TOKEN`, který GitHub odmítl: repozitář je veřejný, token tedy můžete z `wp-config.php` odstranit.
- Plugin vydání odmítne, pokud:
  - je to koncept (draft);
  - tag nemá tvar `vX.Y.Z`;
  - chybí kterýkoli ze souborů `donate-cz-X.Y.Z.zip`, `.zip.sig` a `.zip.sha256`;
  - nesouhlasí SHA-256 (se souborem `.sha256` i s otiskem, který uvádí GitHub);
  - podpis neodpovídá klíči v pluginu.
- Předběžná vydání (pre-release) se nabízejí jen se zapnutým beta kanálem.

Automatické aktualizace se dají zapnout v seznamu pluginů. Na novou verzi `MAJOR` (např. z 1.x na 2.0) plugin automaticky nepřejde; tu je potřeba spustit ručně po přečtení tohoto souboru.

Ruční aktualizace: stáhněte `donate-cz-X.Y.Z.zip` ze stránky GitHub Releases, ověřte ho (`php bin/verify-release.php` z repozitáře nebo porovnáním SHA-256 se souborem `donate-cz-X.Y.Z.zip.sha256`) a nahrajte přes Pluginy → Přidat nový → Nahrát plugin.

## Co dělat, když se migrace nepovede

Plugin přejde do **bezpečného režimu**: nové funkce se nezapnou, správce uvidí chybu a plugin dál přijímá platební notifikace do fronty, takže se žádná platba neztratí.

1. Přečtěte zprávu v Nástroje → Stav systému a v logu.
2. Odstraňte příčinu (nejčastěji chybějící oprávnění databázového uživatele k `ALTER TABLE` nebo plný disk).
3. Klikněte na **Zopakovat aktualizaci databáze**. Po úspěchu se fronta notifikací zpracuje sama (WP-Cron každých pár minut).

Plugin nikdy nemigruje databázi zpět. Návrat ke starší verzi je možný jen obnovením zálohy.

## Kopie šablon v motivu

Pokud máte šablony zkopírované do `{motiv}/donate-cz/`, po aktualizaci porovnejte jejich řádek `@version` se šablonami ve složce `templates/` pluginu. Stav systému zastaralé kopie vypíše. Kopie bez `@version` se považuje za zastaralou.

## Zastaralé a odstraněné funkce

Hooky, šablony, atributy shortcodů a REST endpointy se nejdřív označí jako zastaralé (`_deprecated_*`, upozornění při `WP_DEBUG`) a odstraní se nejdříve o jedno `MINOR` vydání později.

## Zpětně nekompatibilní změny

### 1.0.0

První stabilní vydání. Od této verze platí semantické verzování a deprecation politika výše. Oproti vývojovým verzím 0.x:

- Akce `admin-post` pro refund, ruční označení platby, doplnění dárce a zrušení měsíčního daru vrací uživateli bez oprávnění vždy 403 (dříve u neexistujícího záznamu 404).
- Návrat z platební brány a stavový endpoint čtou parametr poslaný jako pole (`?donation[]=…`) jako prázdný.
- Aktualizace pluginu vyžadují podepsané vydání; vývojové ZIPy bez podpisu updater neinstaluje.

Vývojové verze 0.x neměly veřejné vydání pro produkční weby, proto pro ně neexistuje zvláštní postup přechodu. Pokud jste 0.x používali na zkušebním webu, aktualizujte běžným postupem výše.
