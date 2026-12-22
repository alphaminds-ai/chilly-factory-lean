# Story 117 — Site Builder MCP tools, typed and guarded
Risk: standard (local tooling, tests; no site, workflow, money,
auth or secret change).
Approval: Sohail directed on 2026-12-22 to build Site Builder
MCP tools with typed guarded Git rollback and tool list proof,
test2 only, no direct live edits bypassing Git, pull request or
QA. Green auto-approve after CI green plus independent reviewer
and security PASS on the exact head. Dry-run ON, live parked.
Ask: does Story 117 provide typed guarded MCP tools for
theme.json tokens, templates, parts, patterns and global or
block styles, with preview trigger, DESIGN.md validation and
Git rollback planning, at exact head?
- requires-1: MCP server tools/site-builder-mcp/server.py with
  tools/list proof and typed input schemas, additional
  properties refused.
- requires-2: writes dry-run by default, confirm required,
  applied writes refused unless a named non-main story branch is
  proven in a Git worktree rooted at the repo (detached HEAD and
  no-Git fail closed), only chilly-vanilla writable, traversal
  refused, allowlist block markup only: wp:html, script, iframe,
  form, event handlers, javascript: URLs and unknown blocks or
  shortcodes refused, patterns carry only the PHP header comment
  plus block markup with executable PHP refused, style values
  validated recursively with custom CSS refused, failed
  validation restores the previous file.
- ensures-1: token, template, part, pattern and style read and
  update work in a test working tree; validate_design catches
  hardcoded colours and unsafe markup in existing theme files;
  preview returns an honest not-queued plan for test2 or
  localhost, queues nothing, and refuses live, non-https test2
  and credential URLs; rollback plan accepts backup tags and
  pull request reverts only.
- invariants-1: server never commits, pushes, merges, deploys
  or calls WordPress; test2 only, dry-run ON, live parked.
- failure-1: any guardrail breach fails the test suite.
- forbidden-1: direct live edits, bypassing Git, pull request,
  reviewer, security or QA, weakening validation.
| requires-1 | test:tests/test_story117_site_builder_mcp.py::test_tool_list_proof |
| requires-2 | test:tests/test_story117_site_builder_mcp.py::test_write_refused_on_main |
| ensures-1 | test:tests/test_story117_site_builder_mcp.py::test_validate_preview_rollback_guards |
| invariants-1 | test:tests/test_story117_site_builder_mcp.py::test_tokens_read_update_dry_run_and_apply |
| failure-1 | test:tests/test_story117_site_builder_mcp.py::test_templates_parts_patterns_styles |
| forbidden-1 | test:tests/test_story117_site_builder_mcp.py::test_validate_preview_rollback_guards |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 117.
Story ask: does Story 117 deliver guarded Site Builder MCP
tools with tool list proof, at exact head?
- ASK: each gate names its question, who is asked, Story 117, head.
- CHECK: CI, reviewer, security and test evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids and tool list proof with ids or links, no secret values.
- PICK: merge, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
