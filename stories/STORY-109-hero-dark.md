# Story 109 — Hero card dark surface (DEF-070, issue #168)
Risk: standard (theme token, tests, defect register).
Policy deviation: policy/defects.json gains DEF-070, so the
policy-approved label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only.
Defect: deploy 51077376590 smoke failed hero card dark
rgb(23, 28, 36) want rgb(28, 37, 49): Story 107 moved the
card surface but not the hero-card dark token.
- requires-1: hero-card dark token is #1C2531 in both dark
  blocks, matching the card surface; light unchanged.
- ensures-1: smoke exact colour clauses stay as strong.
- invariants-1: dry-run ON, live parked, test2 only.
- failure-1: any other hero colour fails smoke closed.
- forbidden-1: weakening smoke colours.
| requires-1 | test:tests/test_story109_hero_dark.py::test_hero_dark_token |
| ensures-1 | test:tests/test_story109_hero_dark.py::test_hero_dark_token |
| invariants-1 | test:tests/test_story109_hero_dark.py::test_hero_dark_token |
| failure-1 | test:tests/test_story109_hero_dark.py::test_hero_dark_token |
| forbidden-1 | test:tests/test_story109_hero_dark.py::test_hero_dark_token |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 109.
Story ask: does Story 109 align the hero card dark surface
with the card surface on test2, at exact head?
- ASK: each gate names its question, who is asked, Story 109, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids and DEF-070 with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
