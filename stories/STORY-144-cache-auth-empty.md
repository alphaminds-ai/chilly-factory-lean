# Story 144: empty auth variables are not authorization

DEF-091. Story 143 smoke still private, fresh guest miss
carried no candidate header: candidate gate false before
path check. LiteSpeed commonly sets empty
REDIRECT_HTTP_AUTHORIZATION or PHP_AUTH_USER server values;
isset treats empty as authorization. Fix: authorization and
cookie headers block only when non-empty. Test2 only,
dry-run ON, live parked.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 144.
Story ask: does Story 144 let true guest public pages cache
on test2, at exact head, real auth still private?
- ASK: each gate names question, who, Story 144, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head, stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, timing, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
