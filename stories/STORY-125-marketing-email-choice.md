# Story 125 — Marketing email choice

- ASK: signed-in customer sees Marketing email choice on My Account; default No; Yes/No radio choice can be changed later; saved on own account only; saving sends no marketing email; order, login and other needed email unchanged; keyboard and touch work; no overlap with prices, buttons or footer.
- CHECK: unit/security/design checks, Playwright CLI screenshots and real clicks mobile tablet desktop light dark, exact head; logged-out QA proves section absent; unknown stays unknown.
- DECIDE: merge only green checks plus independent reviewer and security PASS exact head; post-merge QA fail means rollback test2 first, then repair.
- SAVE: DEF-096, contract, regression test, QA marketing-email-125 clause same cycle.
- PICK: activation deadline supplier-stated only next, if ready and approved.
- Scope: test2 only, dry-run on, live parked, Version 1 paused, no money, secrets, payment, provisioning, payout, no marketing email sent. Frontend not Done until Sohail phone check.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 125.
Story ask: does Story 125 add a safe marketing email choice on test2, at exact head?
- ASK: each gate names question, who, Story 125, head.
- CHECK: CI, reviewer, security, Playwright screenshots and clicks evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: DEF-096, verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
