# Story 90 — Repair duplicate skip link (DEF-051, issue #144)
Risk: standard (theme markup, CSS, QA and tests only, no redesign).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy.
Defect: QA run 50996899970 on main a54d334, TOTAL 340 PASS 336
FAIL 4; accessibility-89 failed all 4 views, skipFirst and
skipVisible false. WordPress native a#wp-skip-link with
href #chilly-main is first in body; the Story 89 theme duplicate
a.chilly-skip-link was second in the header, so the first Tab
landed on the native link QA did not assert. DEF-051.
- requires-1: exactly one skip link exists and it is the
  WordPress native a#wp-skip-link to #chilly-main; the theme
  duplicate .chilly-skip-link is removed from header and CSS.
- requires-2: native skip link focus is visible at least 44px
  tall with a 3px solid outline from the focus token, ink in
  light theme and yellow in dark theme.
- ensures-1: QA accessibility-89 asserts the native skip link
  is the first Tab stop, visible on focus, outline solid/3px,
  exactly one skip link with no duplicate, and clicking it
  focuses main#chilly-main and sets the hash, all 4 views.
- ensures-2: every template keeps one main#chilly-main with
  tabindex -1 and all other Story 89 accessibility behaviour
  is unchanged.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, no redesign, no invented claim, no content or
  price change, no QA clause weakened.
- failure-1: if the native skip link or its target is missing
  the QA clause fails closed; rollback is reverting this
  story, no data is written.
- forbidden-1: a second theme skip link, removing focus
  outlines, hiding the skip link from keyboard focus,
  weakening QA clauses, invented facts.
| requires-1 | test:tests/test_story90_skip_link.py::test_native_skip_link_only |
| requires-2 | test:tests/test_story90_skip_link.py::test_native_skip_focus_visible |
| ensures-1 | test:tests/test_story90_skip_link.py::test_qa_asserts_native_skip |
| ensures-2 | test:tests/test_story89_accessibility.py::test_skip_link_and_main_landmark |
| invariants-1 | test:tests/test_story90_skip_link.py::test_native_skip_link_only |
| failure-1 | test:tests/test_story90_skip_link.py::test_qa_asserts_native_skip |
| forbidden-1 | test:tests/test_story90_skip_link.py::test_native_skip_link_only |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 90.
Story ask: does Story 90 repair the duplicate skip link on
test2 with no redesign, at exact head?
- ASK: each gate names its question, who is asked, Story 90, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-051 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
