# Story 145: US-09 header visual gate

DEF-092. US-09 header proof gap: 44x44 targets, label
truncation, Login edge clearance and alignment were not
machine proven. Add QA header-us09-145 all views: every
header control at least 44x44, no truncation, edge
clearance, row alignment, no menu hamburger Get eSIM,
flag and currency symbol, Ask Chilly and bottom bar no
overlap. Header CSS only: login and cart explicit 44px
minimum width and height. Test2 only, dry-run ON.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 145.
Story ask: does Story 145 prove US-09 header on test2,
at exact head, phone and desktop light and dark?
- ASK: each gate names question, who, Story 145, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head, stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, timing, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
