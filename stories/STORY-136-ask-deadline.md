# Story 136 — Ask hide specificity and QA deadline

- ASK: tablet Ask visible over home cards; QA deadline exceeded.
- CHECK: Ask/Help hidden home <=1024, full QA completes.
- DECIDE: green CI reviewer security deploy QA.
- SAVE: DEF-084 until checks.
- PICK: CI guardrail US-09.
Test2 dry-run native only.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 136.
Story ask: does Story 136 hide Ask on home small widths on test2, at exact head?
- ASK: each gate names question, who, Story 136, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
