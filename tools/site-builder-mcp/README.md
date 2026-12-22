# Chilly Site Builder MCP

Typed, guarded MCP tools that project only native WordPress
block-theme capability for the `chilly-vanilla` theme, per
DESIGN.md section 11. Every change goes through Git, contract,
screenshots, clicks, reviewer, security and rollback. This server
never edits the live site directly and never bypasses the pull
request and QA gates.

Run it against a local clone on a story branch:

```bash
python3 tools/site-builder-mcp/server.py --repo /path/to/chilly-factory-lean
```

Protocol: MCP over stdio, newline-delimited JSON-RPC 2.0
(`initialize`, `tools/list`, `tools/call`).

## Tools

| Tool | Inputs | What it does |
| --- | --- | --- |
| `theme_tokens_read` | none | theme.json palette plus light and dark semantic tokens |
| `theme_tokens_update` | `token` (allowlist), `value` (hex), `skin`, `dry_run`, `confirm` | Update one token in theme.json and tokens.css |
| `templates_list` / `templates_read` / `templates_update` | `name`, `content`, `dry_run`, `confirm` | Block templates in `templates/` |
| `parts_list` / `parts_read` / `parts_update` | `name`, `content`, `dry_run`, `confirm` | Template parts in `parts/` |
| `patterns_list` / `patterns_read` / `patterns_update` | `name`, `content`, `dry_run`, `confirm` | Block patterns in `patterns/`, Title and Slug header required |
| `styles_read` / `styles_update` | `path` under `styles.*`, `value`, `dry_run`, `confirm` | Global and block styles in theme.json |
| `validate_design` | none | DESIGN.md rules: theme.json version 3 and schema, required files, semantic tokens, registered parts and templates, pattern headers, hardcoded colour ban, one header logo and one Get eSIM action |
| `preview_screenshot_trigger` | `url`, `viewports`, `schemes` | Queue Playwright screenshots for test2 or localhost only |
| `git_rollback_plan` | `ref` (`theme-backup-*` or `revert-pr-<n>`) | Guarded rollback steps, plan only |
| `git_diff_summary` | none | Current branch and working-tree diff summary |

## Guardrails

- Test2 only. Live hosts are refused by the preview tool. No
  direct live edits, ever.
- Writes land in the local Git working tree only. The server
  never commits, pushes, merges, deploys or calls WordPress.
  Branch, pull request, CI, independent reviewer and security
  verdicts at the exact head, Playwright QA and test2 smoke
  still decide every change.
- Dry-run is the default. Applying needs `dry_run=false` and
  `confirm="APPLY_TO_WORKING_TREE"`, and is refused on `main`.
- Only `wp-content/themes/chilly-vanilla` is writable. The parked
  `chilly-lean` theme is read-only here. Path traversal, script,
  eval and shell content are refused. Content is size-capped and
  must be native block markup.
- Token values must be hex colours from the semantic allowlist.
  Raw colours outside token declarations fail validation, and a
  failed validation after a write restores the previous file.

## Proof

`tests/test_story117_site_builder_mcp.py` starts the real server,
lists the tools, and exercises read, dry-run, apply, confirm,
main-branch refusal, traversal refusal, script refusal, hardcoded
colour validation, live-host refusal and rollback planning.
