# Story 111 — Smoke hello marker hidden (DEF-072, issue #174)
Risk: standard (smoke script, tests, defect register).
Policy deviation: policy/defects.json gains DEF-072, so the
policy-approved label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only.
Defect: deploy 51084159232 smoke failed hello marker missing
because Story 110 hid debug text and smoke read visible text.
- requires-1: smoke reads the data-v2-hello marker element
  and requires it hidden; visible Hello debug text fails.
- ensures-1: schema and marker clauses stay as strong.
- invariants-1: dry-run ON, live parked, test2 only.
- failure-1: missing or visible marker fails smoke closed.
- forbidden-1: weakening schema checks.
| requires-1 | test:tests/test_story111_smoke_hello.py::test_smoke_reads_hidden_marker |
| ensures-1 | test:tests/test_story111_smoke_hello.py::test_smoke_reads_hidden_marker |
| invariants-1 | test:tests/test_story111_smoke_hello.py::test_smoke_reads_hidden_marker |
| failure-1 | test:tests/test_story111_smoke_hello.py::test_smoke_reads_hidden_marker |
| forbidden-1 | test:tests/test_story111_smoke_hello.py::test_smoke_reads_hidden_marker |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 111.
Story ask: does Story 111 make smoke read the hidden hello
marker on test2, at exact head?
- ASK: each gate names its question, who is asked, Story 111, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids and DEF-072 with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
