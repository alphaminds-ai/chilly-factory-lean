# Story 119 — Vanilla mobile hero fits the smoke limit
Risk: standard (vanilla theme CSS, defect record).
Approval: Sohail directed 2026-12-22 to park the old theme,
build the vanilla native theme from scratch, machine enforce
Ask Check Decide Save Pick, and roll back or repair on failure.
Green auto-approve after CI green plus independent reviewer
and security PASS on the exact head. Dry-run ON, live parked,
test2 only.
Ask: does the vanilla mobile hero fit within 560 pixels on
test2 in light and dark mode, without weakening the smoke?
- requires-1: mobile hero and hero card padding reduced in
  chilly-vanilla components.css only; smoke limit unchanged.
- ensures-1: post-merge smoke passes mobile light and dark;
  QA screenshots home, destinations and India plans pass in
  mobile, tablet and desktop, light and dark.
- invariants-1: dry-run ON, live parked, test2 only, old
  theme parked, DESIGN.md followed, tokens only.
- failure-1: hero over 560 fails smoke; repair forward or
  roll back, never called Done.
- forbidden-1: weakening smoke, QA, CI or verdict gates;
  touching the old theme, live, money or secrets.
| requires-1 | test:tests/test_story119_mobile_hero.py::test_mobile_hero_padding_and_defect |
| ensures-1 | qa:smoke mobile hero height |
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 119.
Story ask: does Story 119 fit the vanilla mobile hero within 560 pixels on test2, at exact head?
- ASK: each gate names its question, who is asked, Story 119, head.
- CHECK: CI, reviewer, security, screenshot QA, deploy and smoke evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, FAIL-repair, PARK-decision; green auto-approve unchanged.
- SAVE: DEF-078 record, verdicts, run ids and screenshots with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
Rollback: revert this pull request or redeploy tag
theme-backup-2026-12-22-pre-rebuild to test2 only, then smoke
must pass again.
