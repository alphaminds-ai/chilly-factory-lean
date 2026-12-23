# Story 131 — Login order root repair

- ASK: QA orderXY proves Login last/raised in database header
  structure. Login must be first in right cluster, centre aligned.
- CHECK: header-126-no-menu orderXY all views.
- DECIDE: green CI reviewer security deploy QA.
- SAVE: DEF-084 until phone check.
- PICK: CI guardrail, US-09.
Test2 dry-run native only.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 131.
Story ask: does Story 131 put Login first in header cluster on test2, at exact head?
- ASK: each gate names question, who, Story 131, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
