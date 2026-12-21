# Story 71 — Catalogue finished flag repair (issue #105)
Risk: high
Approval: builder does not merge or apply the policy label; green
auto-approve stays with the coordinator lane after independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. Parked decisions excluded. Audit main
3a80fe307aab8e948c95728f8e2066236ff5c391: smoke run 50870083685
fails with state importing, reason importing, finished 0,
published 3288, total 3288, destinations 226, categories 226.
Counts are complete but the finished flag is stuck. Audit result:
finished is set to 1 only in the sync final write, after the
upsert loop, slug migration and unpublish pass; the lock option
is the writer heartbeat, beaten every 30 seconds and active for
180 seconds; reconcile only demoted stale importing to
incomplete, never promoted counts-complete, and the smoke wait
of 120 seconds was shorter than the 180 second stale window, so
a writer killed after the upserts and a genuinely running import
both failed smoke. DEF-031 records this defect after DEF-030.
- requires-1: catalogue state stays truthful from live counts, stored total, finished flag and heartbeat; complete only when finished and published equals total and destinations are present and categories cover destinations, and importing only while a recent heartbeat proves a live writer.
- ensures-1: reconcile promotes counts-complete with matching snapshot hash and Woo provenance, a stale or absent heartbeat and per-package content verification (SKU, catalogue hash, supplier, price, visibility, dry-run against current supplier rows) to complete with finished 1; counts and provenance alone never promote, because a same-total snapshot change whose writer died before the upserts leaves stale content beside matching counts. Lock clear and state write are compare-and-swap against the exact raw values re-read before writing, the derived cache refreshes in the same request, already-truthful complete returns before snapshot hashing, and repeat reconcile is idempotent with no repeated verification.
- ensures-2: a genuinely running import with heartbeat age 0 to 179 seconds is never promoted, demoted or cleared, renders honest importing with finished 0, and smoke waits once bounded 300 seconds and QA once bounded 240 seconds with finished and lock evidence logged instead of instant fail.
- ensures-3: stale counts-incomplete, provenance mismatch, same-count stale content, incomplete, failed, unknown and pending records never promote; they keep the honest incomplete or failed path and the verifying re-sync, unauthenticated visitors never write catalogue state (reconcile writes only in cron or for an administrator, the scheduler spawns cron after a visitor request), the sync heartbeat runs through slug migration and unpublish with compare-and-swap lock takeover and release, and smoke and QA assertions stay unchanged in strength with no exact product count hardcoded.
- invariants-1: test2 only, dry-run ON, live parked, no fake complete while an active import runs, unknown never PASS, no secret values in code, logs or records, skipped deploy is not Done.
- failure-1: counts below total or a provenance mismatch stays incomplete or failed with its reason, smoke fails named after the bounded wait with state, reason, finished, lock age and counts; rollback is reverting this pull request and redeploying previous main, then smoke must pass again.
- forbidden-1: weakening smoke or QA to pass a broken catalogue, promoting while a heartbeat is recent, promoting on counts or provenance without per-package content proof, unauthenticated catalogue state writes, unconditional lock or state overwrites that can delete a live writer lock, clearing an active lock, hardcoding destinations or counts, live changes, builder self-labelling or merging.
| requires-1 | test:tests/test_story71_catalogue_finished.py::test_lock_active_stale_vs_recent |
| ensures-1 | test:tests/test_story71_catalogue_finished.py::test_reconcile_promotes_stale_counts_complete_idempotent |
| ensures-2 | test:tests/test_story71_catalogue_finished.py::test_active_import_never_promoted_smoke_waits_bounded |
| ensures-3 | test:tests/test_story71_catalogue_finished.py::test_no_promote_without_provenance_or_counts |
| invariants-1 | test:tests/test_story71_catalogue_finished.py::test_contract_acdsp_and_def031 |
| failure-1 | test:tests/test_story71_catalogue_finished.py::test_no_promote_without_provenance_or_counts |
| forbidden-1 | test:tests/test_story71_catalogue_finished.py::test_active_import_never_promoted_smoke_waits_bounded |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 71.
Story ask: does Story 71 make the catalogue finished flag truthful on test2, so counts-complete with no live writer reconciles to finished complete and a running import stays honest importing until it finishes, at the exact head?
- ASK: each gate names its question, who is asked, Story 71, head.
- CHECK: CI, reviewer, security, deploy, smoke and QA run evidence at the exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-031 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
QA clause: catalogue-complete in all 4 views still requires finished flag, reason ok and categories covering destinations, after one bounded catalogue wait on the first view; console errors stay zero, no whitelist.
