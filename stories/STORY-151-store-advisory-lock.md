# Story 151: store save advisory lock

Story 150 simulation on test2, 2026-12-23: two of three stores
saved, rendered 12 plans with markup prices, simulated orders
debited wallet and ledger once with replay duplicate. Third store
stayed busy after a rejected slug steal: the options lock row was
not released reliably on this host. Repair: MySQL advisory lock
per user, connection-scoped, server releases it when the request
ends. Test2 only, live parked, dry-run ON.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 151.
Story ask: does Story 151 let all three throwaway stores save and simulate dry-run on test2 at exact head?
- ASK: each gate names question, who, Story 151, head.
- CHECK: CI, reviewer, security, simulation screenshots exact head, stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, simulation summary, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
