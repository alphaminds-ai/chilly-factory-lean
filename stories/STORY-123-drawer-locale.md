# Story 123 — Mobile drawer priority and configurable locale

- ASK: exact result mobile top bar logo, cart, menu only; account, theme, language, currency, Get eSIM in drawer; desktop controls visible; language scope configurable EN AR HI ES chrome dictionary with Arabic RTL; currency scope configurable, only verified USD enabled, others disabled with reason, never USD value under another label.
- CHECK: CI, reviewer, security, Playwright screenshots and clicks evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: merge only green checks plus reviewer and security PASS exact head; post-merge QA fail means repair forward or rollback test2.
- SAVE: DEF-082, contract, tests, QA clauses updated same cycle.
- PICK: RBAC organisation and ledger core next, disabled dry-run.
- Scope: test2 only, dry-run on, live parked, no money, secrets, payment, provisioning. No WPML or Polylang purchase.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 123.
Story ask: does Story 123 give mobile drawer priority and honest
configurable locale on vanilla test2, at exact head?
- ASK: each gate names question, who, Story 123, head.
- CHECK: CI, reviewer, security, Playwright screenshots and clicks evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: DEF-082, verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
