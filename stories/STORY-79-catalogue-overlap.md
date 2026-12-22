# Story 79 — Catalogue resync overlap smoke/QA failure (DEF-040)
Risk: standard (workflow lane plus scheduler guard).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Audit: QA 50963431762 total 296 pass 289 fail 7 overlapped
staging deploy smoke 50964040033 while catalogue sync was
importing: published flipping 3287/3288, lockActive=1, total
briefly 0, cart and support-ops transient 500. Backup locked
clause passed all 4 views. Catalogue later reached complete
3288/3288 destinations 226 lock inactive, so the loop ended;
the defect is overlap, not catalogue content. Ask Check
Decide Save Pick: check showed two causes, decide serialize.
- requires-1: QA UIUX and staging deploy share one
  repository-wide concurrency lane staging-deploy-test2 with
  cancel-in-progress false, so QA never runs against test2
  while a deploy and its smoke test are running, and a deploy
  never starts during QA.
- requires-2: the catalogue scheduler never schedules or
  spawns another sync from visitor requests while the import
  heartbeat lock is active; no queued duplicate syncs and no
  spawn_cron hammering during a live import.
- ensures-1: a stale or absent lock still schedules the
  repairing re-sync; failed/incomplete bounded 60 second
  retry unchanged; complete derived state still skips sync.
- ensures-2: smoke and QA catalogue clauses unchanged:
  complete only with finished flag, published equals total,
  destinations and categories consistent; unknown never PASS.
- invariants-1: dry-run ON, live parked, test2 only, no
  money, secrets, payment or provisioning; visitors never
  write catalogue state.
- failure-1: if sync genuinely runs long, smoke still fails
  honestly at its bounded timeout; serialization removes the
  self-inflicted overlap load, it does not fake complete.
  Rollback is reverting this story.
- forbidden-1: weakening smoke/QA catalogue clauses, console
  or failed-request whitelists, cancelling a running deploy
  or QA run, promoting importing to complete.
| requires-1 | test:tests/test_story79_catalogue_overlap.py::test_qa_and_deploy_share_one_lane |
| requires-2 | test:tests/test_story79_catalogue_overlap.py::test_scheduler_never_spawns_during_active_import |
| ensures-1 | test:tests/test_story79_catalogue_overlap.py::test_stale_lock_still_schedules_repair |
| ensures-2 | test:tests/test_story79_catalogue_overlap.py::test_catalogue_clauses_unchanged |
| invariants-1 | test:tests/test_story79_catalogue_overlap.py::test_defect_saved_sorted |
| failure-1 | test:tests/test_story79_catalogue_overlap.py::test_no_cancel_in_progress |
| forbidden-1 | test:tests/test_story79_catalogue_overlap.py::test_catalogue_clauses_unchanged |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 79.
Story ask: does Story 79 stop QA, deploy and duplicate sync
spawns overlapping a live catalogue import on test2, at the
exact head, without weakening any catalogue clause?
- ASK: each gate names its question, who is asked, Story 79, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-040 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
