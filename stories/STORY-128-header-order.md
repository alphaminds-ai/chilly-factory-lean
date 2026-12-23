# Story 128 — Header control order and alignment

- ASK: QA screenshots after Story 127 show Login last and raised,
  though DOM order is Login, Cart, dark/light, language, currency.
  Visual order must match that order, aligned centre, all widths.
- CHECK: explicit flex order; QA header-126-no-menu asserts x order.
- DECIDE: green CI plus reviewer/security exact head, deploy test2,
  post-merge QA pass or repair.
- SAVE: DEF-084 stays open until phone check.
- PICK: Story 125, then mobile bottom bar.
Scope test2 dry-run live parked no money/secrets. Native only.
Custom gaps as Story 126.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 128.
Story ask: does Story 128 make header visual order Login Cart theme language currency on test2, at exact head?
- ASK: each gate names question, who, Story 128, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
