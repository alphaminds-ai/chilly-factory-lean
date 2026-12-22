# Story 124 — Header defects and stale QA repair

- ASK: one logo star; no visible duplicate WooCommerce account or mini-cart icons beside Cart; navigation labels translate inside label spans; Ask and Get eSIM QA selectors match visible controls; search dropdown, shop catalogue, pretty slug and toggle checks use live autocomplete index; mobile drawer click never times out on an already-open drawer; days clamp keeps honest USD while AED prices are unverified.
- CHECK: CI, reviewer, security, Playwright CLI screenshots and clicks mobile tablet desktop light dark, exact head; unknown stays unknown.
- DECIDE: merge only green checks plus reviewer and security PASS exact head; post-merge QA fail means repair forward or rollback test2.
- SAVE: DEF-083, contract, regression test, QA header-124 clause same cycle.
- PICK: RBAC organisation and ledger core next, disabled dry-run.
- Scope: test2 only, dry-run on, live parked, Version 1 paused, no money, secrets, payment, provisioning, payout. Frontend not Done until Sohail phone check.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 124.
Story ask: does Story 124 repair header defects and stale QA on vanilla test2, at exact head?
- ASK: each gate names question, who, Story 124, head.
- CHECK: CI, reviewer, security, Playwright screenshots and clicks evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: DEF-083, verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
