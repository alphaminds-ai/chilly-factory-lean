# Story 113 — QA repair flags and plan cards (DEF-073, issue #176)
Risk: standard (theme flag mapping, plan card CSS, tests, defect register).
Policy deviation: policy/defects.json gains DEF-073, so the
policy-approved label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only.
Defect: QA run 51087857440 TOTAL 368 PASS 356 FAIL 12.
flags-106, dest-cards-107 and plan-cards-110 failed in all
four views. Unknown country codes were United States, Cote
d'Ivoire, Curacao and Saint Barthelemy. Japan Unlimited
showed 0 visible of 28 counted, Fixed 27 of 27. The mobile
plan card was huge and empty with the price at the bottom,
and Ask Chilly and Help covered the card.
Ask: does Story 113 give every real country destination its
flag, show every counted Unlimited plan when Unlimited is
clicked, and keep the price at the top of its own card on
mobile and desktop, light and dark, on test2 at exact head?
- requires-1: United States US, Cote d'Ivoire CI, Curacao CW
  and Saint Barthelemy BL resolve through aliases whose code
  exists in the WooCommerce country list; combining accent
  marks are stripped before matching; destination index
  transient moves to v3 so stale codes cannot survive.
- requires-2: plan row has no height 100 percent rule, so a
  shown row cannot collapse or stretch empty; mobile keeps
  radio, name and price in three columns with price top right.
- ensures-1: QA flags-106, dest-cards-107 unknown equals 0
  and plan-cards-110 visible equals count for All, Unlimited
  and Fixed in mobile and desktop, light and dark.
- invariants-1: dry-run ON, live parked, test2 only, no
  invented flag, regional or unknown stays honest globe.
- failure-1: any unknown real country, visible count below
  toggle count, or price detached from its card fails QA.
- forbidden-1: weakening QA clauses or inventing country data.
| requires-1 | test:tests/test_story113_qa_repair.py::test_flag_aliases_and_index |
| requires-2 | test:tests/test_story113_qa_repair.py::test_plan_card_height_and_mobile_price |
| ensures-1 | test:tests/test_story113_qa_repair.py::test_flag_aliases_and_index |
| invariants-1 | test:tests/test_story113_qa_repair.py::test_plan_card_height_and_mobile_price |
| failure-1 | test:tests/test_story113_qa_repair.py::test_plan_card_height_and_mobile_price |
| forbidden-1 | test:tests/test_story113_qa_repair.py::test_flag_aliases_and_index |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 113.
Story ask: does Story 113 fix flags and plan cards on test2,
at exact head?
- ASK: each gate names its question, who is asked, Story 113, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids and DEF-073 with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
