# Story 70 — Catalogue state repair (issue #103)
Risk: high
Approval: builder does not merge or apply the policy label; green
auto-approve stays with the coordinator lane after independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. Parked decisions excluded. Audit main
5545ebecf6efba08065085ff34e8e9e7d7b91de9: smoke runs 50864729385
and 50866185597 fail with state importing, published 3287, total
3288, destinations 0, categories 226, woo 1, dryRun 1, after an
earlier complete catalogue of 3288 published and 226 destinations.
Root cause: the marker took state, total and destinations from the
stored sync option but published and categories live, and
destinations were written only in the final sync write, so one
interrupted sync left importing with destinations rendered 0. One
product is unpublished. Re-sync re-checked every package with
per-package term, post and meta queries and the lock blocked retry
for 900 seconds with no heartbeat, so a killed sync could repeat
without reaching the final write. DEF-030 records this defect
after DEF-028 and DEF-029.
- requires-1: catalogue state derives truthfully from live published count, live destination categories with published supplier products, live categories, the stored total and the import finished flag; complete only when finished and published equals total and destinations are present and categories cover destinations.
- ensures-1: stale importing with no active lock reconciles on init, including deploy-ensure requests, to honest incomplete with a named reason, clears only a stale lock, and schedules the idempotent test2 re-sync; an active import is never demoted.
- ensures-2: re-sync verifies unchanged published products from one bulk map against the same hash, supplier, dry-run, sku, price and visibility invariants, upserts only changed or missing products, heartbeats its lock, and writes finished with live destinations and categories only when live counts agree.
- ensures-3: smoke and QA require state complete, finished flag, reason ok, published equals total with the 3000 floor, destinations at least 200 and categories at least destinations; no exact product count is hardcoded, so a legitimate catalogue change passes only through a finished sync that updates total.
- invariants-1: test2 only, dry-run ON, live parked, no fake complete, unknown never PASS, no secret values in code, logs or records, skipped deploy is not Done.
- failure-1: a genuinely draft or missing product stays incomplete or failed with its reason and smoke fails named with published, total, destinations and categories; rollback is reverting this pull request and redeploying previous main, then smoke must pass again.
- forbidden-1: weakening smoke or QA to pass a broken catalogue, relabelling 3287 of 3288 as complete, hardcoding destinations or counts, clearing an active lock, live changes, builder self-labelling or merging.
| requires-1 | test:tests/test_story70_catalogue_state.py::test_derive_state_transitions |
| ensures-1 | test:tests/test_story70_catalogue_state.py::test_reconcile_stale_importing_idempotent |
| ensures-2 | test:tests/test_story70_catalogue_state.py::test_bulk_resync_heartbeat_and_finished_write |
| ensures-3 | test:tests/test_story70_catalogue_state.py::test_smoke_qa_stricter_not_weaker |
| invariants-1 | test:tests/test_story70_catalogue_state.py::test_contract_acdsp_and_def030 |
| failure-1 | test:tests/test_story70_catalogue_state.py::test_derive_state_transitions |
| forbidden-1 | test:tests/test_story70_catalogue_state.py::test_smoke_qa_stricter_not_weaker |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 70.
Story ask: does Story 70 make the catalogue state on test2 truthful, so complete means a finished import with consistent live counts at the exact head?
- ASK: each gate names its question, who is asked, Story 70, head.
- CHECK: CI, reviewer, security, deploy, smoke and QA run evidence at the exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-030 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
QA clause: catalogue-complete in all 4 views now also requires finished flag, reason ok and categories covering destinations; console errors stay zero, no whitelist.
