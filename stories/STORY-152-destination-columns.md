# Story 152: destination columns desktop mode

DEF-095. Sohail phone screenshots 2026-12-23 22:06 Asia/Dubai:
desktop mode still showed one long full-width destination row
after another. Root cause: pointer coarse rule forced one
column up to 1024px, and 768px rule forced one column.
Sohail approved processing repository code 2026-12-23 22:09
Asia/Dubai. Fix: remove pointer coarse one-column rule for
destination list and steps. 768px destinations two columns.
640px and below stays one compact column. 980 and 1024px
coarse pointer three columns. 1440px three columns unchanged.
QA dest-columns-152 at 390, 768, 980, 1024, 1440 light and
dark, coarse pointer at 980, no overflow, truncation or
overlap, Ask Chilly and bottom bar clear. Test2 only, live
parked, dry-run ON.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 152.
Story ask: does Story 152 prove destination columns at each
width on test2, at exact head, light and dark?
- ASK: each gate names question, who, Story 152, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head, stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, timing, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
