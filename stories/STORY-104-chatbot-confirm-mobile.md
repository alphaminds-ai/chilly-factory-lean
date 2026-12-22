# Story 104 — Chatbot Confirm mobile repair (DEF-065)
Risk: standard (chatbot plugin widget markup, CSS and inline
script, QA clause, story contract, tests and defect register;
no endpoint, auth, consent, secret, money or dry-run change,
no external send added). Policy deviation:
policy/defects.json gains DEF-065, so the policy-approved
label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy.
Defect: Story 103 merged at main 89c16bff, deploy and smoke
run 51045801955 passed, then full QA Playwright CLI run
51046280207 read TOTAL 352 PASS 351 FAIL 1. The only failure
was mobile-light chatbot-plugin-92: confirmVisible false,
confirmRect [0,0,0,0], panelRect [18,8,378,716] in a
390x844 viewport, prompt true, citations 1, panel open,
consent unchecked before ticking, dryRun 1, externalSend 0,
overflow 0. The panel height 708 is its max height
(844 minus 136), so the panel was full. A zero rect is not a
button below a fold: a clipped or scrolled-away button still
has a real rect. Zero means the button was not rendered at
all when QA measured it. In the Story 100 layout Confirm was
the last item inside the form, and the form is the panel grid
row that may shrink to zero height and scroll internally, so
Confirm lived inside the one row that is allowed to collapse
when the panel is full. Its shown state also had no display
rule of its own, only the browser default for a button once
the hidden flag is removed. The script also let any send
answer change Confirm, so a late answer to an earlier
question could hide a Confirm the newest answer had shown.
DEF-065.
First-pass checklist from Story 93 applied: story ask anchor
names Story 104, Ask Check Decide Save Pick section is plain
markdown with no HTML, old tests checked before the change
(Story 95, Story 100 and Story 101 assert chatbot Version
0.1.4, so all three move to 0.1.5 in the same change; the
Story 100 grid row needle still matches because the new row
list keeps its prefix and adds the pinned Confirm row; the
Story 100 test also requires that QA never scrolls Confirm
into view, and this change adds no QA scrolling), defect
register tail checked (DEF-065 after DEF-064, ids sorted),
PHP change is markup, CSS strings and inline script only so
it stays PHPStan-safe with no new PHP types or calls, QA
detail fields confirmHidden, confirmDisplay and confirmCount
are recorded with the detail slice widened to 1200 so they
are not truncated away, and no security surface changes: the
REST route, nonce, consent check, rate limit, secret
handling, ticket hook, dry-run default and external send
behaviour are untouched, and Confirm still only sends the
pending message in ticket mode after the customer clicks it.
- requires-1: Confirm ticket is a direct child of the panel
  after the form, in its own pinned auto grid row (header,
  scrolling log, form, Confirm), never inside the shrinkable
  scrollable form row, so a full panel shrinks and scrolls
  the log and form instead of collapsing Confirm away.
- requires-2: the shown and hidden display of Confirm are
  stated explicitly for the panel child button: display
  block, full width, border box when shown, and display none
  while hidden, with the 44px minimum height kept, so
  unhiding it always renders it inside the panel.
- ensures-1: only the newest send may change Confirm or the
  pending message; a late answer or failure from an earlier
  send returns without touching Confirm, the pending message
  or the external-send marker, and the app still scrolls
  Confirm into view and focuses it when it appears.
- ensures-2: QA chatbot-plugin-92 requires Confirm truly
  visible and hittable with no QA scrolling: exactly one
  button, hidden flag false, computed display not none,
  rect at least 44 by 44, fully inside the viewport and
  fully inside the panel rect, centre hit test on the
  button, and confirmHidden, confirmDisplay, confirmCount,
  confirmRect, panelRect and viewport recorded either way.
  Every earlier chatbot-plugin-92 assertion stays as strong:
  closed by default, consent required and unchecked, dryRun
  1, prompt, citations, dry-run answer after clicking,
  externalSend 0, overflow, theme and Escape close.
- ensures-3: DEF-065 is recorded in policy/defects.json
  with its clause, test and QA marker, ids sorted, after
  DEF-064, and the chatbot plugin version is 0.1.5 in the
  header and the version constant with the Story 95, 100
  and 101 assertions moved.
- invariants-1: dry-run ON, live parked, test2 only,
  unknown never PASS, consent still required before any
  send, no ticket and no external send in dry-run, and no
  QA clause weakened to make a red run green.
- failure-1: if Confirm is missing, duplicated, hidden,
  display none, smaller than 44px, outside the viewport or
  the panel, or not the centre hit target on any view, QA
  fails closed naming the view, the hidden flag, the
  computed display, the count and both rects; rollback is
  reverting this story, no data is written.
- forbidden-1: QA scrolling Confirm into view to mask the
  defect, accepting a zero or unknown rect, dropping the
  hit test or the panel bounds, weakening consent, nonce,
  rate limit, secret or dry-run checks, and live deploy or
  merge from this lane.
| requires-1 | test:tests/test_story104_chatbot_confirm_mobile.py::test_confirm_pinned_panel_row_outside_form |
| requires-2 | test:tests/test_story104_chatbot_confirm_mobile.py::test_confirm_display_explicit_shown_and_hidden |
| ensures-1 | test:tests/test_story104_chatbot_confirm_mobile.py::test_only_newest_send_changes_confirm |
| ensures-2 | test:tests/test_story104_chatbot_confirm_mobile.py::test_qa_requires_truly_visible_no_qa_scroll |
| ensures-3 | test:tests/test_story104_chatbot_confirm_mobile.py::test_version_and_def065_recorded |
| invariants-1 | test:tests/test_story104_chatbot_confirm_mobile.py::test_security_surface_unchanged |
| failure-1 | test:tests/test_story104_chatbot_confirm_mobile.py::test_qa_requires_truly_visible_no_qa_scroll |
| forbidden-1 | test:tests/test_story104_chatbot_confirm_mobile.py::test_qa_requires_truly_visible_no_qa_scroll |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 104.
Story ask: does Story 104 make the chatbot Confirm ticket
button truly visible and hittable inside the panel on
mobile, at the exact head?
- ASK: each gate names its question, who is asked, Story 104, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-065 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
