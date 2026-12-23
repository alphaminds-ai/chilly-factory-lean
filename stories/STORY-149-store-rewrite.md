# Story 149: storefront rewrite hard flush

Story 147 simulation on test2, 2026-12-23: stores saved, partner
page showed storefront links, but /store/SLUG/ returned 404. Soft
rewrite flush did not register the rule on the LiteSpeed host.
Repair: hard flush once, version bump, distinct busy state when a
store save lock is held. Test2 only, live parked, dry-run ON.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 149.
Story ask: does Story 149 make /store/SLUG/ render the storefront
on test2 at exact head, without weakening Story 147 guards?
- ASK: each gate names question, who, Story 149, head.
- CHECK: CI, reviewer, security, simulation screenshots exact head, stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, simulation summary, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
