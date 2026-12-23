# Story 135 — Desktop restore, mobile one column

- ASK: Sohail desktop regression: vertical long cards. Desktop
  three-column destinations, How it works, footer restored. One
  column only phone width or coarse-pointer tablet/phone. Gate
  fails desktop long vertical cards (card width check).
- CHECK: QA desktop dest3 steps3 footer4 cardW<600, mobile one
  column, tablet fine-pointer three columns.
- DECIDE: green CI reviewer security deploy QA. Post-merge fail
  rollback/repair, never Done.
- SAVE: DEF-084 until phone and desktop check.
- PICK: CI guardrail US-09.
Test2 dry-run native only.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 135.
Story ask: does Story 135 restore desktop columns on test2, at exact head?
- ASK: each gate names question, who, Story 135, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
