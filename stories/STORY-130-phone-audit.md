# Story 130 — Phone audit repair and mobile bottom bar

- ASK: Sohail screenshots 2026-12-23 08:34: Engl/$US truncated,
  Login at edge, How it works three tiny columns phone, Ask overlaps
  cards, bottom bar missing, All destinations heading needed.
  Destinations one column correct, keep it.
- CHECK: select widths, login order, steps one column <=1024, Ask
  hidden over popular/all destinations <=1024, bottom bar phone,
  All destinations heading, desktop preserved.
- DECIDE: green CI plus reviewer/security, deploy, QA pass.
- SAVE: DEF-084 until Sohail phone check.
- PICK: CI guardrail, US-09 header. Story 125 async repair.
Test2 dry-run live parked. Native header/footer parts, theme tokens.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 130.
Story ask: does Story 130 fix phone audit defects on test2, at exact head?
- ASK: each gate names question, who, Story 130, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
