# Story 141: guest public page cache

DEF-088. Sohail reported 2026-12-23 18:45 Asia/Dubai test2
not loading. Measured home first byte 1.61s, destinations
1.68s, guest HTML no-store, LiteSpeed miss, Cloudflare
DYNAMIC every visit. Root cause: chilly_staging_no_cache
sent nocache plus purge-all on every test2 page.

Fix, test2 only: allowlist guest GET with no query, no
cookie, no authorization, not logged in, only front page,
/destinations/, shop archive, product category, single
product. Those get public, max-age=60, s-maxage=300,
stale-while-revalidate=600 and LiteSpeed public cache.
Everything else keeps nocache: login, cart, checkout,
account, dashboard, admin, POST, logged-in, cookie or
query bearing. Purge-all on successful deploy-ensure, catalogue sync
completion and service-banner save, so content changes do
not serve stale public HTML and private visits never wipe it. Dry-run ON, live parked,
Version 1 paused. Cloudflare Cache Rule is not changed;
if LiteSpeed hit is not proven after deploy, that approval
is named separately, unknown never PASS.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 141.
Story ask: does Story 141 cache only guest public pages on
test2, at exact head, with private pages still no-store?
- ASK: each gate names question, who, Story 141, head.
- CHECK: CI, reviewer, security, Playwright, timing, cache
  headers evidence at exact head and after test2 deploy;
  stale evidence never counts, unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, timing, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
