# Nastavení GitHubu (ruční kroky pro zadavatele)

Tyto kroky nemůže provést Claude Code ani CI. Proveďte je jednou v repozitáři <https://github.com/novlib/Donate-cz>. Cesty v menu odpovídají anglickému rozhraní GitHubu.

## 1. Účet a organizace

- [ ] Zapněte **dvoufázové ověření (2FA)** pro svůj účet: *Settings (účtu) → Password and authentication*.
- [ ] Pokud repozitář patří organizaci: *Organization settings → Authentication security → Require two-factor authentication* pro všechny členy.
- [ ] Volitelně: nastavte podepisování commitů (SSH nebo GPG klíč) a v ochraně větve vyžadujte podepsané commity.

## 2. Ochrana větve `main`

*Settings → Rules → Rulesets → New branch ruleset* (nebo *Settings → Branches → Add branch protection rule*):

- [ ] Cíl: výchozí větev (`main`).
- [ ] **Require a pull request before merging** (alespoň 1 schválení, pokud je víc správců; *Dismiss stale approvals*; *Require review from Code Owners*).
- [ ] **Require status checks to pass** a vyberte kontroly z workflow `CI` a `Security` (např. `PHP lint (8.1)`, `Versions, phpcs, phpstan`, `PHPUnit (PHP 8.1)`, `actionlint`, `Build and verify ZIP`, `Secret scan (gitleaks)`, `composer audit`, `Taint analysis (Psalm)`). Kontroly se v seznamu objeví po prvním běhu workflow.
- [ ] *Require branches to be up to date before merging*.
- [ ] **Block force pushes** a **Restrict deletions**.
- [ ] Volitelně *Require signed commits*.

## 3. Zabezpečení kódu

*Settings → Code security* (*Advanced Security*):

- [ ] **Dependency graph**: zapnuto.
- [ ] **Dependabot alerts** a **Dependabot security updates**: zapnuto. (Pravidelné aktualizace verzí řídí `.github/dependabot.yml`.)
- [ ] **Secret scanning** a **Push protection**: zapnuto.
- [ ] **Private vulnerability reporting**: zapnuto (na tento kanál odkazuje `SECURITY.md`).
- [ ] **Code scanning**: workflow `security.yml` nahrává výsledky CodeQL; ponechte nastavení *Advanced* (ne *Default setup*), aby se analýzy nezdvojovaly.

## 4. GitHub Actions

*Settings → Actions → General*:

- [ ] *Actions permissions*: povolte jen akce z GitHubu a vybraných ověřených tvůrců, nebo ponechte všechny akce (všechny jsou ve workflow připnuté na SHA commitu).
- [ ] **Workflow permissions: Read repository contents and packages permissions** (jen pro čtení). Workflow si vyšší oprávnění žádají samy jen tam, kde je potřeba (`release.yml`, job `publish`).
- [ ] Vypněte *Allow GitHub Actions to create and approve pull requests*.
- [ ] *Fork pull request workflows*: *Require approval for all external contributors*.

## 5. Prostředí `release` a podpisový klíč

*Settings → Environments → New environment* s názvem **`release`**:

- [ ] **Required reviewers**: vy (případně další správce). Každé vydání pak čeká na ruční schválení.
- [ ] *Deployment branches and tags*: **Selected branches and tags**, pravidlo pro tagy `v*.*.*`.
- [ ] Vygenerujte podpisový klíč na svém počítači (s PHP 8.1+ a rozšířením sodium):

  ```sh
  php bin/make-signing-key.php
  ```

- [ ] Do *Environment secrets* prostředí `release` přidejte secret **`DCZ_SIGNING_SECRET_KEY`** se **soukromým** klíčem z výstupu skriptu.
- [ ] Soukromý klíč uložte i offline (správce hesel). Nikam jinam ho nevkládejte a nikdy ho necommitujte.
- [ ] **Veřejný** klíč předejte vývojáři; vloží se do `PUBLIC_KEYS` v `includes/Updates/ReleaseVerifier.php`.

Podpis je povinný: bez secretu `release.yml` skončí chybou. Po podpisu workflow ještě ověří balíček skriptem `php bin/verify-release.php` proti veřejnému klíči v pluginu, takže vydání podepsané jiným klíčem se nezveřejní. Plugin bez platného podpisu aktualizaci odmítne.

## 6. Tagy

*Settings → Rules → Rulesets → New tag ruleset*:

- [ ] Cíl: tagy `v*`.
- [ ] Zakázat mazání a přepisování (*Restrict deletions*, *Block force pushes*), vytváření jen pro správce (*Restrict creations* s výjimkou pro vás).

## 7. Kontrola po nastavení

- [ ] Otevřete testovací PR a ověřte, že běží workflow `CI` a `Security` a že bez zelených kontrol nejde PR sloučit.
- [ ] Ověřte, že push s testovacím „tajemstvím“ (např. falešný klíč z dokumentace gitleaks) zablokuje Push protection.
