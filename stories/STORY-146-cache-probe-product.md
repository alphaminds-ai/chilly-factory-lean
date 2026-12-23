# Story 146: cache probe product link from category

DEF-093. QA run 51376800875: 601 total, 600 pass, 1 fail.
cache-141-public-private failed only because home HTML has
no direct product link, prodPath empty, while home,
destinations, shop and category were public LiteSpeed hit
and private probes no-store. Fix probe: derive product link
from category page body when home has none. Test2 only.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 146.
Story ask: does Story 146 prove product cache on test2,
at exact head, without weakening private probes?
- ASK: each gate names question, who, Story 146, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head, stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, timing, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
