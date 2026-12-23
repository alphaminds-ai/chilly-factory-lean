# Story 142: cache buffer flush repair

DEF-089. Story 141 merged and deployed test2, smoke run
51369269945 failed cache-141: guest home stayed private
no-store. LiteSpeed hit on second request and destinations
first byte improved 2.44s to 0.70s, but public upgrade never
landed. Cause: ob_start default chunk flush sends headers
before shutdown decision on large pages.

Fix: ob_start with chunk size 0 so buffer holds to shutdown,
diagnostic X-Chilly-Cache header naming public or veto or
headers-sent, smoke asserts first guest response not reload
cookie-bearing response. Test2 only, dry-run ON, live parked.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 142.
Story ask: does Story 142 make guest public cache upgrade
land on test2, at exact head, private still no-store?
- ASK: each gate names question, who, Story 142, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head, stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, timing, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
