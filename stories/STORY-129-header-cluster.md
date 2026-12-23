# Story 129 — Header cluster and readable phone columns

- ASK: Sohail phone screenshot 2026-12-23 08:17: Cart overlaps logo,
  controls crowded left, Login isolated far right, theme tiny,
  English no flag, USD no symbol; Popular destinations and How it
  works three tiny columns on phone. Logo left; right cluster Login,
  Cart, theme, language with flag, currency with symbol; same height,
  aligned, no overlap or huge gap. Popular and steps one column at
  phone/tablet width, desktop preserved.
- CHECK: QA header order/gaps/flag/symbol, dest one column <=1024,
  steps one column <=1024, desktop 3/3/4.
- DECIDE: green CI plus reviewer/security exact head, deploy, QA.
- SAVE: DEF-084 stays until Sohail phone check.
- PICK: Story 125 then bottom bar.
Test2 dry-run live parked no money/secrets. Native only.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 129.
Story ask: does Story 129 fix header cluster and phone columns on test2, at exact head?
- ASK: each gate names question, who, Story 129, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
