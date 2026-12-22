# Story 115 — Plan card markup (DEF-075, issue #181)
Risk: standard (theme markup, tests, defect register).
Policy deviation: policy/defects.json gains DEF-075, so the
policy-approved label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only.
Defect: QA run 51102666671 TOTAL 508 PASS 502 FAIL 6.
plan-cards-110 failed in five views: Japan All 55 visible,
Unlimited 0 visible of 28 counted, Fixed 27 of 27. The live
plan card put a details block inside a span, WordPress
inserted a paragraph tag inside it, and the browser nested
rows inside other rows, so hiding Fixed rows also hid the
Unlimited rows inside them. This is the same defect Sohail
saw on India: Unlimited shows no plans.
Ask: does Story 115 make every counted Unlimited plan visible
when Unlimited is clicked, on mobile, tablet and desktop,
light and dark, at exact head?
- requires-1: plan main and price wrap are div elements, so
  the details block sits inside a div and no paragraph tag is
  inserted inside a span.
- ensures-1: QA plan-cards-110 visible equals count for All,
  Unlimited and Fixed in every view, price and details inside
  their own card, screenshots taken.
- invariants-1: dry-run ON, live parked, test2 only, counts
  and plan types still derived from published products.
- failure-1: visible count below toggle count fails QA.
- forbidden-1: weakening QA or hardcoding plan types.
| requires-1 | test:tests/test_story115_plan_markup.py::test_plan_markup_divs |
| ensures-1 | test:tests/test_story115_plan_markup.py::test_plan_markup_divs |
| invariants-1 | test:tests/test_story115_plan_markup.py::test_plan_markup_divs |
| failure-1 | test:tests/test_story115_plan_markup.py::test_plan_markup_divs |
| forbidden-1 | test:tests/test_story115_plan_markup.py::test_plan_markup_divs |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 115.
Story ask: does Story 115 fix Unlimited plan visibility on
test2, at exact head?
- ASK: each gate names its question, who is asked, Story 115, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids and DEF-075 with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
