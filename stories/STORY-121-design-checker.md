# Story 121 — DESIGN.md corrections and shared design checker
Risk: standard (theme.json schema pin, checker, docs, defect).
Approval: Sohail 2026-12-22 clean native rebuild, DESIGN.md
reference, Site Builder MCP separate lane shares checker path.
Green auto-approve after CI green plus reviewer and security
PASS exact head. Dry-run ON, live parked, test2 only.
Ask: are the 2026-12-22 DESIGN.md corrections machine checked
by one shared checker the MCP lane can call?
- requires-1: theme.json pins WordPress 6.6 schema, version 3.
- requires-2: scripts/factory/design_check.py fails hardcoded
  and modern colours outside token files, duplicate header or
  footer, missing palette, shadow or radius tokens.
- ensures-1: checker passes real vanilla theme; bad fixtures
  fail; DESIGN.md records contrast, drawer, database override
  and WebMCP gaps honestly, never Done without proof.
- invariants-1: dry-run ON, live parked, test2 only, old theme
  parked, no MCP server duplication in this story.
- failure-1: checker pass on bad fixture fails this story.
- forbidden-1: weakening gates, old theme repairs, live,
  money, secrets, claiming unproven thresholds Done.
| requires-1 | test:tests/test_story121_design_checker.py::test_real_theme_passes |
| requires-2 | test:tests/test_story121_design_checker.py::test_bad_fixtures_fail |
| ensures-1 | test:tests/test_story121_design_checker.py::test_cli_exit_codes |
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 121.
Story ask: does Story 121 machine check the DESIGN.md
corrections through one shared checker, at exact head?
- ASK: each gate names question, who, Story 121, head.
- CHECK: CI, reviewer, security, checker, screenshots exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: DEF-080, verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
Rollback: revert this pull request or redeploy tag
theme-backup-2026-12-22-pre-rebuild to test2 only, smoke again.
