# Story 139: restore flag code and card shadow on phone rows

DEF-087. Full QA run 51291584434 after Story 138 deploy:
590 passed, 4 failed. Mobile light and dark failed flags-106
and dest-cards-107 because Story 138 hid the two-letter flag
code and removed the card shadow. Do not weaken those gates.

Fix: phone flag code visible again at 0.5625rem, subtle card
shadow restored. Compact rows stay 56-72px, one column,
desktop three columns untouched. Test2 only, dry-run ON,
live parked, Version 1 paused.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 139.
Story ask: does Story 139 restore flag code and card shadow
on phone rows on test2, at exact head, keeping compact rows?
- ASK: each gate names question, who, Story 139, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
