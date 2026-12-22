# Story 120 — Vanilla asset version follows file change
Risk: standard (vanilla theme enqueue, defect record).
Approval: Sohail directed 2026-12-22 park old theme, vanilla
native theme, machine Ask Check Decide Save Pick, repair or
roll back on failure. Green auto-approve after CI green plus
independent reviewer and security PASS exact head. Dry-run ON,
live parked, test2 only.
Ask: does a deployed vanilla CSS change reach visitors instead
of a stale cached copy under a fixed version string?
- requires-1: tokens, components and toggle script versions
  derive from theme version plus file change time.
- ensures-1: post-merge smoke passes mobile hero at most 560
  light and dark; QA screenshots home, destinations, India.
- invariants-1: dry-run ON, live parked, test2 only, old theme
  parked, DESIGN.md followed.
- failure-1: stale asset or hero over 560 fails smoke; repair
  forward or roll back, never Done.
- forbidden-1: weakening smoke, QA, CI or verdict gates;
  touching old theme, live, money or secrets.
| requires-1 | test:tests/test_story120_asset_version.py::test_asset_version_filemtime |
| ensures-1 | qa:smoke mobile hero height asset version |
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 120.
Story ask: does Story 120 stop stale vanilla CSS hiding a
deployed change on test2, at exact head?
- ASK: each gate names its question, who is asked, Story 120, head.
- CHECK: CI, reviewer, security, screenshots, deploy, smoke exact head; unknown unknown.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: DEF-079, verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, named owner.
Rollback: revert this pull request or redeploy tag
theme-backup-2026-12-22-pre-rebuild to test2 only, smoke again.
