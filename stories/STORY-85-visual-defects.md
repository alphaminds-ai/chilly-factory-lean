# Story 85 — Visual defects from E2E screenshots (DEF-046, issue #134)
Risk: standard (theme CSS, fine-print renderer, cart panel).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Audit: E2E visual QA run 50977620992 screenshots, inspected
mobile light home, mobile dark destination, desktop light
home, mobile light cart. Three defects: hero eyebrow text
dark on dark, fine print duplicate labels, cart page showing
dry-run panel plus Woo empty cart. That is DEF-046.
- requires-1: hero eyebrow text is the yellow token on the
  dark pill in light and dark, readable at a glance.
- requires-2: fine print never repeats its label; a supplier
  value starting with the field label has that one prefix
  stripped, other values unchanged, absent stays not provided.
- ensures-1: cart and checkout show one dry-run panel only,
  no duplicate Woo empty-cart block below it.
- ensures-2: QA proves eyebrow colour, no duplicate fine
  labels on the destination page, single cart empty message,
  mobile/desktop light/dark, no overflow.
- invariants-1: dry-run ON, live parked, test2 only, prices
  and facts still derive live, no money or secrets.
- failure-1: a value that is only the label becomes empty
  after stripping and must not render blank; guard it.
  Rollback is reverting this story.
- forbidden-1: hiding defects, weakening contrast or QA
  clauses, inventing plan facts.
| requires-1 | test:tests/test_story85_visual_defects.py::test_eyebrow_contrast |
| requires-2 | test:tests/test_story85_visual_defects.py::test_fine_print_no_duplicate_label |
| ensures-1 | test:tests/test_story85_visual_defects.py::test_single_cart_panel |
| ensures-2 | test:tests/test_story85_visual_defects.py::test_qa_visual_defects_clause |
| invariants-1 | test:tests/test_story85_visual_defects.py::test_fine_print_no_duplicate_label |
| failure-1 | test:tests/test_story85_visual_defects.py::test_label_only_value_guarded |
| forbidden-1 | test:tests/test_story85_visual_defects.py::test_eyebrow_contrast |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 85.
Story ask: does Story 85 fix the three screenshot defects on
test2 without changing plan truth, at the exact head?
- ASK: each gate names its question, who is asked, Story 85, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-046 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
