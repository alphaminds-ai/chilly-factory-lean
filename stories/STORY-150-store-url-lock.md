# Story 150: store URL and lock cache repair

Story 149 simulation on test2, 2026-12-23: storefront pretty URL
still 404 after hard flush on this LiteSpeed host, and a reseller
save after a rejected slug steal returned busy because the direct
options lock insert bypassed the option cache. Repair: canonical
storefront link uses the store page with chilly_store query value,
which renders today; lock reads invalidate option cache first.
Pretty URL stays a later host task, named not claimed. Test2 only,
live parked, dry-run ON.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 150.
Story ask: do three throwaway stores render and simulate end to
end dry-run on test2 at exact head after this repair?
- ASK: each gate names question, who, Story 150, head.
- CHECK: CI, reviewer, security, simulation screenshots exact head, stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, simulation summary, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
