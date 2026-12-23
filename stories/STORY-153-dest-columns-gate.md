# Story 153: destination columns gate repair

DEF-095. QA run 51404550114: 609 pass, 2 fail. Only
dest-columns-152 at 390 light and dark failed overlap:
fixed bottom bar overlays scrollable text at first scroll
position, which is inherent to a fixed bar. Correct proof:
Ask Chilly never overlaps destination text, and last
destination card scrolls clear above bottom bar. Cookie
choice dismissed before screenshot so cards are visible.
Columns already proven: 390 one 358x61, 768 two, 980 and
1024 coarse three, 1440 three 373x92. Test2 only, live
parked, dry-run ON.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 153.
Story ask: does Story 153 prove destination columns and
bottom bar clearance on test2 at exact head?
- ASK: each gate names question, who, Story 153, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head, stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, timing, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
