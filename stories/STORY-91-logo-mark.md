# Story 91 — Repair accessibility-89 logo mark (DEF-052, issue #146)
Risk: standard (theme CSS, QA detail slices and tests only, no
redesign, no markup change).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy. The chatbot plugin is the
next story after this repair; it is not built in this lane.
Defect: QA run 51001263222 on main e21d454, TOTAL 340 PASS 336
FAIL 4; accessibility-89 failed all 4 views. Skip fields are
now true after Story 90 (skipFirst, skipVisible, mainFocused,
labels, aria, imgsAlt, headings, tapMin 44, chatEscape), but
the 380-char detail slice truncated at logoMark, hiding
logoMarks, logoMarkVisible, footerOutsideMain, overflow and
theme. Diagnosis from the artifact results.json, its home
screenshots and the rendered test2 home page: one footer
element sits after the closing main element, overflow is
0 and theme is correct in neighbouring clauses in every
view, while the header logo
mark renders as a plain glyph with no yellow rounded box and
the dot in text colour in every view, although the base
.chilly-logo-mark rule sets background var(--chilly-yellow)
and color #101418. Computed background is transparent, so
logoMarkVisible is false in all 4 views. DEF-052.
- requires-1: logo mark renders with a visible yellow
  background and ink glyph in light and dark, header and
  footer, restated last in style.css with the explicit
  high-specificity selector .chilly-logo>span.chilly-logo-mark
  and explicit background-color #FFD02E, color #101418.
- requires-2: logo dot keeps its contrast colour in both
  themes under the same explicit selector scope, and no rule
  colours every logo span again (Story 89 repair preserved).
- ensures-1: QA accessibility-89 keeps every assertion,
  including logoMarkVisible and footerOutsideMain, and its
  detail slice is 1000 with the record slice 1200 so a future
  failure always shows logoMarks, logoMarkVisible,
  footerOutsideMain, overflow and theme in full.
- ensures-2: skip link, main landmark, focus, labels, aria,
  headings, tap targets and chatbot Escape behaviour from
  Stories 89 and 90 are unchanged.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, no redesign, no invented claim, no content or
  price change, no QA clause weakened.
- failure-1: if the mark still computes transparent the QA
  clause fails closed with the full field detail visible;
  rollback is reverting this story, no data is written.
- forbidden-1: weakening or removing the logoMarkVisible or
  footerOutsideMain assertions, hiding the mark, a second
  skip link, removing focus outlines, invented facts, and
  building the chatbot plugin in this lane.
| requires-1 | test:tests/test_story91_logo_mark.py::test_logo_mark_explicit_visible |
| requires-2 | test:tests/test_story91_logo_mark.py::test_logo_dot_contrast_both_themes |
| ensures-1 | test:tests/test_story91_logo_mark.py::test_qa_full_detail_not_weakened |
| ensures-2 | test:tests/test_story89_accessibility.py::test_skip_link_and_main_landmark |
| invariants-1 | test:tests/test_story91_logo_mark.py::test_logo_mark_explicit_visible |
| failure-1 | test:tests/test_story91_logo_mark.py::test_qa_full_detail_not_weakened |
| forbidden-1 | test:tests/test_story91_logo_mark.py::test_qa_full_detail_not_weakened |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 91.
Story ask: does Story 91 repair the accessibility-89 logo
mark failure on test2 with no redesign, at exact head?
- ASK: each gate names its question, who is asked, Story 91, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-052 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story (chatbot plugin), park or discard, named owner or lane, no idle blocked work.
