# Story 58 dashboard deploy-ensure (dead-letter remediation, issue #75)
Cause: Story 24 page ensure is admin-gated; no admin visited test2, so
anonymous smoke truthfully failed (run 50821330696, marker missing,
/factory-dashboard/ 404). Fix the class; never weaken smoke, marker,
private-page, shortcode or DEF-021 occupant checks.
Risk high: workflow + auth hook. Policy-approved; reviewer + security exact-head PASS + green CI before merge. Dry-run ON, live parked, Version 1 paused, test2 only.
## Contract (EARS)
- When staging deploy uploads code to test2, it shall then generate a
  fresh 256-bit random token in the deploy job's memory only, upload
  it by FTPS (prot_p) to the protected plugin data dir
  (`data/deploy-ensure-token.txt`, .htaccess deny-all, smoke-proven
  not web-readable), and present it once by HTTPS POST header
  `X-Chilly-Deploy-Ensure` to test2. Token shall never be in repo,
  logs, job outputs/env files, URL, or the smoke job (separate runner;
  smoke stays anonymous and asserts marker ready as before).
- When the plugin receives that header on test2, it shall accept only
  POST + 64-hex token, `hash_equals` against the token file, delete
  (consume) the token file before any ensure, and only then run the
  existing Story 24 ensure (private page, shortcode, content preserved,
  DEF-021 occupant checks unchanged). It shall reply state only
  (ready 200 / invalid-or-missing 409), no pipeline data or secrets.
- If token is absent, malformed, wrong, file absent/malformed, method
  not POST, or host not test2, then no write and no token deletion
  shall happen (generic 403; absent header = normal request untouched).
- If token is correct but older than 15 minutes (or future-dated
  beyond 60s skew), it shall be consumed and nothing ensured (410).
  Replay of a consumed token shall be 403 with no write. If deletion
  fails, nothing shall be ensured (500, fail closed).
- If deploy-ensure does not return ready, deploy shall fail truthfully
  (occupant still needs a human); deploy shall FTPS-delete any
  unconsumed token file on failure. Admin ensure path unchanged.
- Forbidden: anonymous ensure, weakening smoke/marker, public page,
  token in URL/log/repo, live, auto-approve, dashboard approval.
## Evidence
Red tests first (accept/reject/replay/expiry/occupant/repair/off-host/non-POST + workflow static), PR CI green, reviewer + security exact head, merge, deploy smoke marker ready + anonymous no-leak + token path not web-readable. Unknown never PASS.
