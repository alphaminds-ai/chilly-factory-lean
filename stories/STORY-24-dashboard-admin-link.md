# Story 24 dashboard admin link and live snapshot proof
Approved: Sohail 2026-12-21 Batch A Stories 24-27, one lane each.
Story 23 clean-code gates accepted report-only, no blocking claim.
Risk standard: read-only display plus idempotent private-page ensure on
test2 only; no money/auth/supplier/secrets surface. Dry-run ON,
auto-approve OFF, Version 1 paused, live parked.
## Contract (EARS)
- When an admin loads test2, the system shall ensure page `factory-dashboard`
  exists, is private, and contains `[chilly_factory_dashboard]`,
  repairing a public/draft/shortcode-missing page without discarding
  its existing content; off test2 or for non-admins it shall change
  nothing (no anonymous write, Story 22 gate kept). Marker/smoke
  prove the resulting state and fail if missing/invalid.
- When an admin (manage_options) views test2, the system shall show
  one admin-bar link "Factory Dashboard" to `/factory-dashboard/`;
  non-admins and other hosts shall get no such link.
- The dashboard shall show the five stages with activities/blockers
  and the synchronous/asynchronous/remediation toggle from the real
  snapshot (Story 22), with snapshot time shown.
- If the snapshot is older than 60 minutes, from the future, missing
  a source, missing its time, superseded, or not five stages, then it
  shall be labelled stale/unknown, never PASS; stage count shown
  shall be the actual count, never hardcoded.
- Anonymous visitors shall see no pipeline data and no snapshot file;
  a footer marker shall prove only page state (ready/missing/invalid)
  and shortcode presence, with no counts, status or secrets.
- Feedback DEF-020/DEF-021 (reviewer/security FAIL at 9f44d20):
  all expected source keys (stories, metrics, defects, prs, issues,
  runs, guardrails, source_head) shall be present and ok, source
  head non-empty, and any future snapshot time stale/unknown; only
  an exact page-type, exact-slug, private, shortcode page shall be
  ready or repaired in place, and an attachment/post/trash/
  wrong-slug object shall never be ready or updated. Slug occupancy
  shall be checked across page+attachment including trash (every
  status) before inserting: if the exact slug is occupied by a
  non-exact object or occupancy cannot be verified, the system shall
  insert nothing, however often admin init runs (no insert loop, no
  factory-dashboard-2/-3 write amplification), the marker shall stay
  invalid/missing and smoke shall fail truthfully until a human
  clears the occupant; the inserted post shall be verified to have
  the exact slug (a raced suffixed stray is removed), and a plain
  post slug, a separate namespace, shall not block creation.
- Forbidden: hardcoded counts/status, public access, secrets, live,
  Version 1, auto-approve, approving from the dashboard.
## Evidence
Red tests first, local CI, PR CI, independent reviewer exact head,
merge, deploy smoke (marker ready + anonymous no-leak), QA
mobile/desktop light/dark clause, Sohail phone check. Unknown is
never PASS; skipped smoke/QA is not Done.
