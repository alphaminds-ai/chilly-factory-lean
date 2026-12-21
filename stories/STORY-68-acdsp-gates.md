# Story 68 — Ask Check Decide Save Pick gates (issue #99)
Approval: green auto-approve (green checks plus independent reviewer
and security PASS on exact head = policy label, merge, deploy test2;
red/FAIL = repair; money, live, secrets, big decisions park for
Sohail). Dry-run ON, live parked, test2 only. Parked decisions
excluded. Builder does not apply the policy label. Audit main
f1ff982: policy/defects.json + policy_gate.py, check_contract.py,
verdict_gate.py exact-head, dashboard_snapshot.py, FactoryDashboard
admin-only locked logged-out, approval queue, metrics report exist;
reuse them, no duplicate system. DEF register ended DEF-027;
security FAIL on PR 100 found gate-forgery evasions, so DEF-028
was added in the bounded repair with regression tests.
- requires-1: policy/gates.json lists all 12 gates (contract, build/local verify, CI anti-gaming, reviewer, security, policy label, merge, staging deploy, smoke, QA 4 views, phone acceptance, metrics/policy update), each with ask/check/decide/save/pick and the four decide outcomes, definitions in plain English.
- ensures-1: validator fails CI on missing/malformed gate or field; decide() PASS only on PASS evidence at exact head; unknown or stale head never PASS; money/live/secrets/big parks; unfixable FAIL discards and rewrites.
- ensures-2: changed story contracts in a pull request must carry the Ask Check Decide Save Pick section; old contracts untouched.
- ensures-3: dashboard shows the 12 gates with all five Ask Check Decide Save Pick fields as a record, status unknown or stale only; it never renders PASS from the builder-editable snapshot/repo file (proof is exact-head CI plus reviewer and security verdicts on GitHub); logged-out stays locked with no admin content leaked.
- failure-1: missing policy or source means gates unknown, never PASS; rollback: revert pull request, snapshot regenerates.
- forbidden-1: invented PASS, stale-head PASS, secret values, builder self-labelling, live changes, duplicate gate system.
| requires-1 | test:tests/test_story68_acdsp_gates.py::test_policy_complete |
| ensures-1 | test:tests/test_story68_acdsp_gates.py::test_mutations_fail |
| ensures-2 | test:tests/test_story68_acdsp_gates.py::test_contract_checker |
| ensures-3 | test:tests/test_story68_acdsp_gates.py::test_snapshot_and_dashboard |
| failure-1 | test:tests/test_story68_acdsp_gates.py::test_snapshot_and_dashboard |
| forbidden-1 | test:tests/test_story68_acdsp_gates.py::test_mutations_fail |
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 68.
Story ask: does every gate ask, check, decide, save and pick in
policy, contract and dashboard status for Story 68 exact head?
- ASK: each gate names its question, who is asked, Story 68, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, dashboard snapshot, metrics and policy defects with ids or links, no secret values.
- PICK: merge/deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
QA clause: gates-acdsp, all 4 views. Logged-out factory dashboard
shows locked or login, no gates panel and no admin content leaked,
no overflow. Admin panel content is unit-proven in PHP render test.
