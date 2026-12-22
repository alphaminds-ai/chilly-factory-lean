# Story 76 — Backup restore readiness admin view (issue #115, DEF-037)
Risk: high (admin surface, export manifest, restore wording).
Approval: builder does not merge or apply the policy label; green
auto-approve stays with the coordinator lane after independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Builder does not deploy while QA is running; pull request only.
Audit (main 7f68e4e): no backup, restore or export code or docs
exist in the repo and no last-backup time is recorded anywhere, so
readiness was unknowable, there was no manifest to compare a
restored clone against, and no written restore drill. Catalogue
live counts (Story 70), the core user counter and the dry-run order
table already exist and are reused. That gap is DEF-037, next after
DEF-036 verified on main. Helper-only: pure decision, manifest,
checklist and drill helpers plus the smallest admin wiring; no new
endpoint family, table, backup engine or restore mechanism.
- requires-1: an administrator (manage_options) on the test2 host
  sees a Backup readiness page showing last backup as unknown with
  the reason that no backup time is recorded by this site, an export
  manifest of counts only (catalogue published, destinations and
  categories from the live counts, users total, dry-run orders
  total), a readiness checklist whose items are unknown or manual
  only, and ordered restore drill steps for a staging clone.
- requires-2: the page is admin-only in depth: menu capability
  manage_options, render re-checks capability and test2 host through
  the pure decision helper and fails 403 with no manifest data, no
  shortcode, no nopriv handler, no AJAX or REST surface.
- ensures-1: last backup is honestly unknown, never a date and
  never ready; a count that cannot be read is unknown or null in
  the manifest, never zero, and the checklist checks nothing off by
  itself, so unknown never renders as PASS.
- ensures-2: the manifest is allowlisted count keys with
  non-negative integer values only; extra keys are dropped and any
  other value becomes unknown, so no personal data and no secret
  values can ride along, and the page offers no download at all.
- ensures-3: the restore drill is written steps only, done by hand
  on a separate staging clone with its own database, comparing
  counts with the manifest and checking login, search, cart and
  dry-run checkout; this page makes no backup and restores nothing.
- invariants-1: test2 only, dry-run ON, live parked, unknown never
  PASS, no secret values in code, logs or records, skipped deploy
  is not Done; catalogue, user, order and support flows unchanged.
- failure-1: non-admin or wrong host fails closed 403 with no
  manifest, checklist or drill data; storage error makes the
  affected count unknown rather than zero or a guessed value.
  Rollback is reverting this story and redeploying previous main;
  the page wrote nothing, so no state needs cleaning up.
- forbidden-1: making or downloading a backup, downloading secret
  values or personal data, a download endpoint, destructive restore
  or restoring over the live site, invented last-backup dates,
  counts presented as zero when unknown, a second backup system,
  secrets, live changes, builder self-labelling or merging.
| requires-1 | test:tests/test_story76_backup_readiness.py::test_admin_only_status_page |
| requires-2 | test:tests/test_story76_backup_readiness.py::test_admin_only_status_page |
| ensures-1 | test:tests/test_story76_backup_readiness.py::test_last_backup_unknown_honest |
| ensures-2 | test:tests/test_story76_backup_readiness.py::test_manifest_counts_only |
| ensures-3 | test:tests/test_story76_backup_readiness.py::test_drill_steps_no_restore |
| invariants-1 | test:tests/test_story76_backup_readiness.py::test_qa_locked_clause_and_defect |
| failure-1 | test:tests/test_story76_backup_readiness.py::test_admin_only_status_page |
| forbidden-1 | test:tests/test_story76_backup_readiness.py::test_drill_steps_no_restore |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 76.
Story ask: does Story 76 give an admin-only backup readiness page
with last backup honestly unknown, a counts-only export manifest
with no personal data and no secret values, a checklist that
checks nothing off by itself and restore drill steps for a staging
clone, downloading and restoring nothing, at the exact head?
- ASK: each gate names its question, who is asked, Story 76, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-037 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
QA clause: backup-readiness-locked added in qa-uiux/run.mjs before
the existing delete-request-logged-out clause, asserted in all 4
views (desktop and mobile, light and dark): logged out, the backup
readiness admin URL is fetched with redirects off (Story 77
DEF-038 pattern) and must redirect to the same-origin
/wp-login.php path only, a bare 403 or 200 never passing, with no
readiness marker, no manifest and no last-backup line. The QA
clause never navigates to wp-admin, logs in, downloads or
restores anything. Unknown never PASS. Rewrite note: old PR 116
closed unmerged; this rewrite fixes its reviewer findings (own
test banned a word the page used; unreadable catalogue count
could render as zero) with per-query error capture and nullable
counts, fresh reviewer and security verdicts required.
