# Story 112: presentation reset (DEF-071)

Ask: scrap presentation, Saily-level hierarchy only, own branding/assets/text/prices, native theme.json/templates/parts/patterns, semantic tokens, primitive cards, clean header/footer, flags aligned, plan price attached, toggle works, Ask/Help clear, adaptive mobile/tablet/desktop light/dark.
Check: local CI, visual gate, Playwright screenshots and clicks post-merge.
Decide: green exact head reviewer and security only; post-merge QA fail means rollback.
Save: DEF-071, this contract, tests.
Pick: next only after Save.

Official source: developer.wordpress.org global settings and styles (theme.json version 3, settings presets become CSS custom properties, styles root/element/block). Gate validates version, settings, styles, templateParts, palette slugs, templates/parts exist. Site Builder MCP: typed/guarded/Git/rollback only, no direct live edits; MCP itself not built in this slice, unknown.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 112.
Story ask: does Story 112 reset presentation with primitive cards and theme.json tokens at the exact head?
- ASK: each gate names its question, who is asked, Story 112, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-071 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
