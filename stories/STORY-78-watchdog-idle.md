# Story 78 — Idle-line watchdog must start work (DEF-039)
Risk: standard (factory policy and decision script only).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Audit: on 2026-12-22 the line sat idle from about 01:36 Dubai
while Story 76 rewrite and ready stories waited. The hourly
check reported idle again and again and started nothing. Sohail
asked why and named the watchdog failure. That is DEF-039, next
after DEF-038 verified on main. Ask Check Decide Save Pick
failed at Pick: no next lane was picked.
- requires-1: a watchdog decision exists in policy as code
  (policy/gates.json) and scripts/factory/watchdog.py: idle
  line (no open pull request, no active lane) with ready work
  returns start-next-lane, and the hourly lane must start that
  lane in the same run, not only report idle.
- requires-2: idle line with no ready story picked returns
  raise-defect; unknown state returns raise-defect; unknown
  never PASS and idle is never reported as fine.
- ensures-1: an active lane or open pull request returns
  report-progress, so the watchdog never starts a duplicate
  lane over running work.
- ensures-2: the hourly status lane applies this decision
  every run and records Ask, Check, Decide, Save, Pick with
  the action taken; a start-next-lane action with no lane
  started is a defect, not a status line.
- invariants-1: dry-run ON, live parked, test2 only, no money,
  live, secrets or parked decision item is auto-started;
  green auto-approve rules unchanged.
- failure-1: if the next lane cannot start, the watchdog
  raises the defect to Sohail with the blocker named instead
  of repeating an idle report. Rollback is reverting this
  story; no site state changes.
- forbidden-1: report-only idle status, duplicate lanes,
  auto-starting parked decision items, weakening any gate.
| requires-1 | test:tests/test_story78_watchdog.py::test_idle_with_ready_work_starts_lane |
| requires-2 | test:tests/test_story78_watchdog.py::test_idle_no_ready_is_defect_not_fine |
| ensures-1 | test:tests/test_story78_watchdog.py::test_active_lane_reports_progress |
| ensures-2 | test:tests/test_story78_watchdog.py::test_policy_and_defect_saved |
| invariants-1 | test:tests/test_story78_watchdog.py::test_unknown_never_pass |
| failure-1 | test:tests/test_story78_watchdog.py::test_idle_no_ready_is_defect_not_fine |
| forbidden-1 | test:tests/test_story78_watchdog.py::test_policy_and_defect_saved |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 78.
Story ask: does Story 78 make the watchdog start the next lane
when the line is idle with ready work, and raise a defect
otherwise, at the exact head?
- ASK: each gate names its question, who is asked, Story 78, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-039 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
