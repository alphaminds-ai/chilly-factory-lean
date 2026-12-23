# Story 132 — Ask hide scope repair

- ASK: QA view-exception mobile/tablet: chat button hidden on
  support page by popular-destinations rule. Hide Ask/Help only
  on home popular and all-destinations, not support.
- CHECK: full QA no view-exception.
- DECIDE: green CI reviewer security deploy QA.
- SAVE: DEF-084 until phone check.
- PICK: CI guardrail US-09.
Test2 dry-run native only.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 132.
Story ask: does Story 132 scope Ask hiding correctly on test2, at exact head?
- ASK: each gate names question, who, Story 132, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
