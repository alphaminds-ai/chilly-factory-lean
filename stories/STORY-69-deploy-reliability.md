# Story 69 — Deploy reliability (issue #101)
Risk: high
Approval: green auto-approve (green checks plus independent reviewer
and security PASS on exact head = policy label, merge, deploy test2;
red/FAIL = repair; money, live, secrets, big decisions park for
Sohail). Dry-run ON, live parked, test2 only. Parked decisions
excluded. Builder does not apply the policy label. Audit main
e97097d: concurrency already cancel-in-progress false, so cancelled
smokes 50853760811, 50855242420, 50858566247 were 10-minute job
timeouts: the catalogue wait ran per view up to 240 silent 5-second
polls plus reload, hammering a throttled origin into unknown.
Deploy-ensure 500 runs 50841200328, 50853297444 made one attempt.
QA 50852031299 failed 261/262 on one goto timeout. Smoke captured
no console errors. DEF-029 records this defect.
- requires-1: smoke finishes reliably inside its job timeout: one bounded logged catalogue wait, an internal deadline that fails with a named error, progress logs, and a step timeout inside the job timeout.
- ensures-1: navigation and deploy-ensure retry only transient 429, 500, 502, 503, 504 or timeout responses with bounded backoff; assertion failures, including a 200 without ready and every marker check, are never retried.
- ensures-2: deploy and QA concurrency serialize with cancel-in-progress false, so a newer run queues and never cancels the previous smoke or QA into unknown.
- ensures-3: deploy-ensure mints and uploads a fresh single-use token on every attempt; the previous token is consumed, expired or overwritten and deleted after each attempt; token values are never printed or saved.
- ensures-4: smoke captures console and page errors in all 4 views and fails on any, with no whitelist; QA keeps zero console errors and gains the same transient-only navigation retry plus a deadline inside its job timeout.
- invariants-1: test2 only, dry-run ON, live parked, no secret values in code, logs or records, skipped deploy is not Done, unknown never PASS.
- failure-1: transient origin failure beyond the bounded retries fails with a named status, attempt and elapsed time, never cancelled/unknown; rollback is reverting this pull request and redeploying previous main, then smoke must pass again.
- forbidden-1: retrying assertion failures, whitelisting console errors, reusing a deploy-ensure token, cancelling in-progress smoke, raising timeouts without evidence, live changes, builder self-labelling.
| requires-1 | test:tests/test_story69_deploy_reliability.py::test_smoke_bounded_deadline_and_step_timeout_inside_job |
| ensures-1 | test:tests/test_story69_deploy_reliability.py::test_retry_only_transient_never_assertions_no_console_whitelist |
| ensures-2 | test:tests/test_story69_deploy_reliability.py::test_concurrency_serializes_never_cancels_in_progress |
| ensures-3 | test:tests/test_story69_deploy_reliability.py::test_deploy_ensure_fresh_token_per_transient_attempt |
| ensures-4 | test:tests/test_story69_deploy_reliability.py::test_retry_only_transient_never_assertions_no_console_whitelist |
| invariants-1 | test:tests/test_story69_deploy_reliability.py::test_contract_acdsp_and_def029 |
| failure-1 | test:tests/test_story69_deploy_reliability.py::test_smoke_bounded_deadline_and_step_timeout_inside_job |
| forbidden-1 | test:tests/test_story69_deploy_reliability.py::test_retry_only_transient_never_assertions_no_console_whitelist |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 69.
Story ask: does Story 69 make deploy, smoke and QA finish with a
named result instead of cancelled or unknown at the exact head?
- ASK: each gate names its question, who is asked, Story 69, head.
- CHECK: CI, reviewer, security, deploy, smoke and QA run evidence at the exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-029 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
QA clause: existing QA clauses unchanged in all 4 views; navigation
retry is transient-only and console errors stay zero, no whitelist.
