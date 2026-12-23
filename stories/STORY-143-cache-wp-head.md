# Story 143: cache decision at wp_head

DEF-090. Story 142 smoke 51371285743 still failed cache-141
and fresh guest probes carried no X-Chilly-Cache header at
all: shutdown decision never sent headers, buffer already
flushed by then. Move final decision to wp_head priority
999 while candidate buffer is held, add candidate and veto
reason diagnostic headers. Set-Cookie after wp_head remains
bounded by LiteSpeed refusing cookie responses and QA
no-Set-Cookie probe. Test2 only, dry-run ON, live parked.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 143.
Story ask: does Story 143 land public cache headers on
test2 guest pages, at exact head, private still no-store?
- ASK: each gate names question, who, Story 143, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head, stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, timing, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
