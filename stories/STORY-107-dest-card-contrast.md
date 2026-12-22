# Story 107 — Destination card contrast and alignment (DEF-068, issue #164)
Risk: standard (theme CSS, flag name matching, QA clause,
tests, defect register; no auth, money, secret or dry-run
change). Policy deviation: policy/defects.json gains DEF-068,
so the policy-approved label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only.
Sohail screenshot defect, 2026-12-22: destination alignment
not correct, page too white, destinations cannot be told apart
from the background. Flags also showed the globe for real
countries whose supplier name differs from the WooCommerce
name (Brunei Darussalam, China mainland, Cote d'Ivoire,
Curacao, Democratic Republic of the Congo and others).
QA run 51065033194 also failed only on QA deadline in
mobile-dark, 350 of 351 passed; flags-106 itself passed.
- requires-1: destination cards use one consistent grid:
  flag, then name over plans and price, then chevron, same
  baseline on every card, long names wrap cleanly in two
  lines at most without pushing price out of line.
- requires-2: card surface, border and shadow clearly differ
  from the page background in light and dark; the page is no
  longer plain white behind white cards.
- ensures-1: flag matching normalises accents, apostrophes,
  punctuation and parenthetical parts, and accepts a supplier
  name that starts with the WooCommerce name; three supplier
  aliases (Turkey, both Congos) map only when that code exists
  in the WooCommerce list. Globe stays only for true regional
  or unknown destinations.
- ensures-2: QA dest-cards-107 checks computed card and page
  backgrounds differ, border is visible, card grid columns,
  name and meta alignment, flags for US, GB, BN, CN, CI, CW
  and CD on all-destinations, overflow and theme, mobile and
  desktop, light and dark, with screenshots. Ask and Help
  keep their reserved footer safe area so price is not covered
  at page end.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, prices, plans and links unchanged.
- failure-1: same-colour card and background, misaligned
  name or price, missing flag for a real country, or overflow
  fails QA closed; rollback is reverting this story.
- forbidden-1: weakening QA, invented flags, external images.
| requires-1 | test:tests/test_story107_dest_cards.py::test_card_grid_alignment |
| requires-2 | test:tests/test_story107_dest_cards.py::test_surface_contrast_light_dark |
| ensures-1 | test:tests/test_story107_dest_cards.py::test_flag_name_matching_executed |
| ensures-2 | test:tests/test_story107_dest_cards.py::test_qa_and_defect_recorded |
| invariants-1 | test:tests/test_story107_dest_cards.py::test_card_grid_alignment |
| failure-1 | test:tests/test_story107_dest_cards.py::test_qa_and_defect_recorded |
| forbidden-1 | test:tests/test_story107_dest_cards.py::test_flag_name_matching_executed |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 107.
Story ask: does Story 107 make destination cards stand out from the background
with aligned flag, name and price on test2, at exact head?
- ASK: each gate names its question, who is asked, Story 107, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids and DEF-068 with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
