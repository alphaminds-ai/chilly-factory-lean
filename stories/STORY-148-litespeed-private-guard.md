# Story 148: LiteSpeed private guard

DEF-094. QA run 51380201200: 601 total, 600 pass, 1 fail,
cache-141-public-private only. Login, wallet and wp-login sent
private no-store headers but LiteSpeed served hit; cookie,
authorization and query home requests received the guest public
hit. Retrieval happens before PHP, so headers alone cannot fix
it. Sohail approved 2026-12-23 20:34 Asia/Dubai: process the
repository code and LiteSpeed cache repair on test2 only.

Fix, test2 only, live parked, dry-run on, no Cloudflare change:
server guard block prepended to test2 .htaccess by the existing
token-gated deploy-ensure (existing WordPress and LiteSpeed
rules preserved verbatim, backup in deny-all plugin data dir),
bypassing LiteSpeed for private paths, non-GET, any query, any
cookie and any authorization; shutdown header re-assert as last
word plus litespeed_control_set_nocache for private responses;
deploy purge clears stored private-named copies once. Guest GET
no cookie/query/authorization home, destinations, shop,
category and product stay public cached with LiteSpeed hit.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 148.
Story ask: does Story 148 make cache-141-public-private pass
on test2 at exact head, private never hit, public still hit?
- ASK: each gate names question, who, Story 148, head.
- CHECK: CI, reviewer, security, full QA evidence exact head,
  stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, timing, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
