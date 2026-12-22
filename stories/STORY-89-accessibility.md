# Story 89 — Accessibility audit fixes (DEF-050, issue #142)
Risk: standard (theme markup and CSS only, no redesign).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only.
Audit: Saily coverage item 24. No skip link or main landmark,
yellow-only focus (about 1.5:1 on white), select and textarea
missing focus style, search outline removed with no pill ring,
chatbot Escape dropped focus, header links under 44px, logo
dot low contrast, footer h3 skipped a heading level. DEF-050.
- requires-1: a skip link is the first header element and every
  template wraps content in one main landmark with id
  chilly-main and tabindex -1, so keyboard users can jump past
  the header on home, page, single, 404 and destination pages.
- requires-2: focus is clearly visible in light and dark theme
  for links, buttons, inputs, selects, textareas and summaries,
  and the search pill shows a focus ring around its input.
- ensures-1: chatbot Escape closes the panel and returns focus
  to the Help button; header navigation links and FAQ summaries
  are at least 44px tall; the logo dot colour passes contrast
  on light and dark backgrounds.
- ensures-2: footer column headings are h2 so heading order
  does not skip a level; cart count changes are announced with
  aria-live polite; existing labels on language, currency,
  search, theme toggle and chatbot controls are unchanged.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, no redesign, no invented claim, no content or
  price change, existing QA clauses unchanged.
- failure-1: if the skip target is missing the QA clause fails
  closed; rollback is reverting this story, no data is written.
- forbidden-1: removing focus outlines, hiding the skip link
  from keyboard focus, weakening QA clauses, invented facts.
| requires-1 | test:tests/test_story89_accessibility.py::test_skip_link_and_main_landmark |
| requires-2 | test:tests/test_story89_accessibility.py::test_focus_visible_both_themes |
| ensures-1 | test:tests/test_story89_accessibility.py::test_chatbot_escape_targets_contrast |
| ensures-2 | test:tests/test_story89_accessibility.py::test_heading_order_and_labels |
| invariants-1 | test:tests/test_story89_accessibility.py::test_skip_link_and_main_landmark |
| failure-1 | test:tests/test_story89_accessibility.py::test_skip_link_and_main_landmark |
| forbidden-1 | test:tests/test_story89_accessibility.py::test_focus_visible_both_themes |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 89.
Story ask: does Story 89 fix the audited accessibility gaps
on test2 with no redesign, at exact head?
- ASK: each gate names its question, who is asked, Story 89, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-050 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
