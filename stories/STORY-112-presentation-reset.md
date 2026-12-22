# Story 112: presentation reset (DEF-071)

Ask: scrap presentation, Saily-level hierarchy only, own branding/assets/text/prices, native theme.json/templates/parts/patterns, semantic tokens, primitive cards, clean header/footer, flags aligned, plan price attached, toggle works, Ask/Help clear, adaptive mobile/tablet/desktop light/dark.
Check: local CI, visual gate, Playwright screenshots and clicks post-merge.
Decide: green exact head reviewer and security only; post-merge QA fail means rollback.
Save: DEF-071, this contract, tests.
Pick: next only after Save.

Official source: developer.wordpress.org global settings and styles (theme.json version 3, settings presets become CSS custom properties, styles root/element/block). Gate validates version, settings, styles, templateParts, palette slugs, templates/parts exist. Site Builder MCP: typed/guarded/Git/rollback only, no direct live edits; MCP itself not built in this slice, unknown.

## Ask Check Decide Save Pick
- ASK: story 112 presentation reset primitive cards theme.json tokens adaptive hierarchy.
- CHECK: unit, PHPStan, security, Playwright screenshots and clicks mobile tablet desktop light dark, screenshot artifact required; unknown never PASS.
- DECIDE: green only exact head reviewer security visual pass; else repair dead-letter discard rewrite; post-merge failure rollback.
- SAVE: defect policy test status saved before Done.
- PICK: next ready only after Save; idle watchdog starts or raises defect.
