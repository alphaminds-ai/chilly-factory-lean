# Story 114 — Ask Help stack and tablet header (DEF-074, issue #179)
Risk: standard (theme CSS, tests, defect register).
Policy deviation: policy/defects.json gains DEF-074, so the
policy-approved label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only.
Defect: QA run 51096476459 TOTAL 330 PASS 316 FAIL 14.
mirror-home-101 failed in all six views because Ask Chilly
covered Help. Clicking Help timed out because Ask Chilly
intercepted the click, so later clauses never ran. On tablet
Get eSIM sat below the logo row.
Ask: does Story 114 stack Ask Chilly above Help with a clear
gap so both buttons can be clicked, and put logo and Get eSIM
on one centred row on tablet, light and dark, at exact head?
- requires-1: Help sits at bottom 12 right 12; Ask Chilly
  from the chatbot plugin sits above it at bottom 72, so the
  two buttons never overlap and Help stays clickable.
- requires-2: tablet widths 641 to 1024 use the mobile header
  order: logo first, Get eSIM second on the same row, then
  navigation, controls, account, cart and theme toggle.
- ensures-1: QA mirror-home-101 askHelpStacked true and
  get-esim-aligned pass in mobile, tablet and desktop,
  light and dark, with screenshots.
- invariants-1: dry-run ON, live parked, test2 only.
- failure-1: any overlap, intercepted Help click, or Get eSIM
  below the logo row fails QA.
- forbidden-1: hiding either button or weakening QA clauses.
| requires-1 | test:tests/test_story114_ask_help_tablet.py::test_ask_help_stack |
| requires-2 | test:tests/test_story114_ask_help_tablet.py::test_tablet_header_order |
| ensures-1 | test:tests/test_story114_ask_help_tablet.py::test_ask_help_stack |
| invariants-1 | test:tests/test_story114_ask_help_tablet.py::test_tablet_header_order |
| failure-1 | test:tests/test_story114_ask_help_tablet.py::test_ask_help_stack |
| forbidden-1 | test:tests/test_story114_ask_help_tablet.py::test_tablet_header_order |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 114.
Story ask: does Story 114 fix Ask Help and tablet header on
test2, at exact head?
- ASK: each gate names its question, who is asked, Story 114, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids and DEF-074 with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
