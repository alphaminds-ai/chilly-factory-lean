# Story 117 — No autop on destination (DEF-076, issue #184)
Risk: standard (theme render filter, tests, defect register).
Policy deviation: policy/defects.json gains DEF-076, so the
policy-approved label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only.
Defect: QA run 51110227322 TOTAL 174 PASS 168 FAIL 6, every
view timed out clicking the second plan row. Live HTML shows
paragraph tags inserted inside plan labels, around the radio,
the plan name div and the details block. The browser then
nests cards inside cards: one giant card, price at the
bottom, next plan inside the previous plan. This is the
nested yellow border defect Sohail reported on India.
Ask: does Story 117 render the destination shortcode without
paragraph wrapping, so each plan is its own card, price at
the top, Unlimited shows its counted plans, and plan rows
can be clicked, in every view at exact head?
- requires-1: a render_block filter returns the raw
  shortcode output only for the exact destination shortcode
  block; every other block is untouched.
- ensures-1: QA plan-cards-110 visible equals count for All,
  Unlimited and Fixed, plan row click works, no view
  exception, screenshots in mobile, tablet and desktop,
  light and dark.
- invariants-1: dry-run ON, live parked, test2 only.
- failure-1: nested cards, paragraph tags inside plan
  labels, or click timeout fails QA.
- forbidden-1: disabling autop site-wide or weakening QA.
| requires-1 | test:tests/test_story117_no_autop.py::test_no_autop_filter |
| ensures-1 | test:tests/test_story117_no_autop.py::test_no_autop_filter |
| invariants-1 | test:tests/test_story117_no_autop.py::test_no_autop_filter |
| failure-1 | test:tests/test_story117_no_autop.py::test_no_autop_filter |
| forbidden-1 | test:tests/test_story117_no_autop.py::test_no_autop_filter |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 117.
Story ask: does Story 117 fix nested plan cards on test2, at
exact head?
- ASK: each gate names its question, who is asked, Story 117, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids and DEF-076 with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
