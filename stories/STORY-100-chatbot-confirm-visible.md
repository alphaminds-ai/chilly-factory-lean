# Story 100 — Chatbot Confirm ticket visible on mobile (DEF-061)
Risk: standard (chatbot plugin panel CSS grid, log and form
scroll areas, confirm scroll and focus in the widget script,
plugin version, QA visibility assertion and tests only; no
endpoint, consent, secret, money or auth change, dry-run
ticket flow unchanged).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy. The policy-approved label
is still required before merge because policy/defects.json
and an old version assertion line change in this pull request.
Defect: QA run 51030117521 on main 251c0fe reported TOTAL
318 PASS 317 FAIL 1. Desktop light, desktop dark and mobile
light passed every clause; only mobile-dark failed, with
view-exception page.click Timeout 30000ms waiting for
.chilly-ai-confirm, element is not visible, after chatbot,
chatbot-handoff and chatbot-close had passed in the same
view. The Confirm ticket button was unhidden by the
ticket_confirm reply but sat below the fold of the panel:
the panel was one scrolling box capped at min(70vh, 560px),
so after three questions, answers and citations the log
pushed the form, and Confirm at its foot, out of the visible
panel area on a 390 by 844 phone. A real user faced the same
hidden button and had to discover panel scrolling to confirm
a ticket. DEF-061. Note on overlap: Story 99 may land first
and may also touch policy or QA files (and DEF-060); this
story was built on main 251c0fe where the defect tail is
DEF-059, its test accepts DEF-059 or DEF-060 immediately
before DEF-061, and any conflict on the defects tail or QA
file must be resolved by keeping both stories, never by
dropping either clause.
First-pass checklist from Story 93 applied: story ask anchor
names Story 100, Ask Check Decide Save Pick section is plain
markdown with no HTML, old tests checked before the version
bump (tests/test_story95_chatbot_qa_repair.py asserted
chatbot Version 0.1.1 and moves to 0.1.2 with the bump;
tests/test_story92_chatbot.py asserts calc(100vw - 24px),
dark theme and confirm presence, all kept), defect register
tail checked (DEF-061 after DEF-059 on this base, DEF-060
reserved for Story 99, ids sorted), PHP change is CSS and
widget script strings only so PHPStan surface is unchanged,
QA detail not truncated (chatbot-plugin-92 detail stays
slice 1000 and now carries confirmRect, panelRect and
viewport), and no security, SSRF, visibility or consent
surface changes. The QA clause is strengthened, not
weakened: Confirm must be visibly rendered before the click,
and QA never scrolls it into view itself.
- requires-1: the chatbot panel keeps Send and Confirm
  ticket visible on mobile. The panel is a grid of header,
  scrolling log and pinned form, capped at
  min(720px, calc(100dvh - 76px)) with a 100vh fallback, so
  it fits the viewport above the Ask Chilly button; the log
  scrolls internally (minmax 48px row, overflow-y auto) and
  the form row can shrink and scroll on very short screens
  instead of pushing Confirm below the panel fold.
- requires-2: when a ticket_confirm reply unhides Confirm
  ticket, the widget itself scrolls it into view with
  scrollIntoView block nearest and focuses it with
  preventScroll, as a chat app would, so the user sees and
  can act on the confirmation without hunting for it.
- requires-3: QA chatbot-plugin-92 proves Confirm is
  visibly rendered before clicking, in all four views, with
  no QA scrollIntoView: confirmVisible requires a rect at
  least 44px tall fully inside the viewport and a centre
  hit test landing on the button, recorded with confirmRect,
  panelRect and viewport; QA clicks only when visible, so a
  hidden Confirm fails the clause closed with rects in the
  log instead of a 30 second click timeout.
- ensures-1: every existing chatbot-plugin-92 assertion
  stays (closed by default, consent required and unchecked,
  dry-run, labelled, ticket prompt, citations, external send
  zero, overflow, theme, Escape closes), and the dry-run
  no-ticket text is still required after the Confirm click.
- ensures-2: chatbot plugin Version bumps to 0.1.2 in the
  header and CHILLY_CHATBOT_VERSION, and the Story 95
  version assertion moves with it, so caches and the asset
  version move with the repair.
- ensures-3: DEF-061 is recorded in policy/defects.json
  with its clause, test and QA marker, ids sorted, after
  DEF-059 on this base or DEF-060 if Story 99 lands first.
- invariants-1: dry-run ON, live parked, test2 only,
  unknown never PASS, no redesign, no invented claim, no
  consent or endpoint change, no QA clause weakened, and
  the Story 92 grounded answers and Story 95 closed-panel
  click rules stay exactly as strong.
- failure-1: if Confirm is again below the fold or covered
  on any view, chatbot-plugin-92 fails closed with
  confirmVisible false and the rects visible in the log and
  results.json; rollback is reverting this story, no data
  is written.
- forbidden-1: QA scrolling Confirm into view to mask the
  defect, counting a hidden or off-viewport Confirm as
  visible, removing the consent box or ticket confirmation
  step, shrinking tap targets below 44px, invented facts,
  and live deploy or merge from this lane.
| requires-1 | test:tests/test_story100_chatbot_confirm_visible.py::test_panel_grid_log_scrolls_form_pinned |
| requires-2 | test:tests/test_story100_chatbot_confirm_visible.py::test_confirm_scrolled_into_view_and_focused |
| requires-3 | test:tests/test_story100_chatbot_confirm_visible.py::test_qa_asserts_confirm_visible_no_qa_scroll |
| ensures-1 | test:tests/test_story100_chatbot_confirm_visible.py::test_qa_asserts_confirm_visible_no_qa_scroll |
| ensures-2 | test:tests/test_story100_chatbot_confirm_visible.py::test_plugin_version_bumped_old_test_moved |
| ensures-3 | test:tests/test_story100_chatbot_confirm_visible.py::test_def061_recorded |
| invariants-1 | test:tests/test_story100_chatbot_confirm_visible.py::test_panel_grid_log_scrolls_form_pinned |
| failure-1 | test:tests/test_story100_chatbot_confirm_visible.py::test_qa_asserts_confirm_visible_no_qa_scroll |
| forbidden-1 | test:tests/test_story100_chatbot_confirm_visible.py::test_qa_asserts_confirm_visible_no_qa_scroll |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 100.
Story ask: does Story 100 repair the QA 51030117521
mobile-dark chatbot Confirm ticket visibility failure by
keeping Confirm visibly rendered in the panel, at the
exact head?
- ASK: each gate names its question, who is asked, Story 100, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-061 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
