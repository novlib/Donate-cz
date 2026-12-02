## Summary

<!-- What does this change and why? Link the milestone (M0–M10) or issue. -->

## Checklist

- [ ] Conventional Commit title (`feat:`, `fix:`, `sec:`, `docs:`, `refactor:`, `test:`, `chore:`)
- [ ] `CHANGELOG.md` updated under `[Unreleased]`
- [ ] Tests added or updated; `composer check` passes locally
- [ ] User-facing strings are translatable (`donate-cz` text domain)

## Security checklist

- [ ] No secrets, keys, tokens, `.env`, PEM files or real donor data in the diff (`gitleaks` pre-commit hook ran)
- [ ] All input is sanitized/validated; all output is escaped late for its context
- [ ] Every state-changing admin action checks a capability **and** a nonce
- [ ] Every REST route has a real `permission_callback` (no unexplained `__return_true`) and argument validation
- [ ] Database access only through `$wpdb->prepare()`; sort/filter columns are whitelisted
- [ ] Payment state changes only from verified server-to-server notifications or active status queries, never from the donor's return URL
- [ ] Amounts are recalculated on the server; idempotency and amount/currency/mode checks are kept
- [ ] Redirects only to the own domain or an explicit allow-list
- [ ] Outgoing HTTP only to fixed hosts with TLS verification on
- [ ] No secrets or personal data written to logs or error messages
- [ ] New GitHub Actions are pinned to a commit SHA; workflow permissions are minimal
- [ ] Each threat from spec chapter 23.1 touched by this change has a test
