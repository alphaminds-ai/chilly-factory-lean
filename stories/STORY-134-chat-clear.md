# Story 134 — Chat clear of bottom bar

- ASK: mobile chat click covered by bottom bar; tablet accessibility
  chatEscape false because chat hidden over home cards by design.
- CHECK: chat above bottom bar mobile; accessibility accepts hidden
  chat proof at small widths; full QA pass.
- DECIDE: green CI reviewer security deploy QA.
- SAVE: DEF-084 until phone check.
- PICK: CI guardrail US-09.
Test2 dry-run native only.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 134.
Story ask: does Story 134 clear chat from bottom bar on test2, at exact head?
- ASK: each gate names question, who, Story 134, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
