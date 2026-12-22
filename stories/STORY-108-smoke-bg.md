# Story 108 — Smoke background mirror (DEF-069, issue #166)
Risk: standard (smoke and visual baseline colour expectations,
tests, defect register; no site behaviour change). Policy
deviation: policy/defects.json gains DEF-069, so the
policy-approved label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only.
Defect: Story 107 changed page background from white to
#F1F5F9 light and #0B0F14 dark so cards stand out. Deploy
51073568236 smoke still expected white body and failed:
body bg rgb(241, 245, 249) want rgb(255, 255, 255).
- requires-1: staging smoke expects body rgb(241, 245, 249)
  light and rgb(11, 15, 20) dark, card rgb(255, 255, 255)
  light and rgb(28, 37, 49) dark, exact values, no weakening.
- ensures-1: visual baseline version 3 records the same
  colours with the Story 107 reason; every other smoke and
  visual clause stays as strong.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS.
- failure-1: any other body or card colour fails smoke closed
  naming the view; rollback is reverting this story.
- forbidden-1: accepting any colour, dropping the check.
| requires-1 | test:tests/test_story108_smoke_bg.py::test_smoke_colours_exact |
| ensures-1 | test:tests/test_story108_smoke_bg.py::test_baseline_v3 |
| invariants-1 | test:tests/test_story108_smoke_bg.py::test_smoke_colours_exact |
| failure-1 | test:tests/test_story108_smoke_bg.py::test_smoke_colours_exact |
| forbidden-1 | test:tests/test_story108_smoke_bg.py::test_baseline_v3 |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 108.
Story ask: does Story 108 mirror smoke and visual baseline to
the Story 107 contrast colours on test2, at exact head?
- ASK: each gate names its question, who is asked, Story 108, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids and DEF-069 with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
