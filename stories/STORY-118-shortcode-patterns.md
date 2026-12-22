# Story 118 — Pattern shortcodes render, not raw text
Risk: high (theme patterns, Site Builder MCP validator).
Approval: Sohail Proceed 2026-12-22, park old theme, vanilla
native theme, machine enforced contract. Green auto-approve
after CI green plus independent reviewer and security PASS on
the exact head. Dry-run ON, live parked, test2 only.
Ask: do home search, popular destinations and destination
plans render on test2 instead of raw shortcode text?
- requires-1: vanilla patterns use wp:html with one exact
  do_shortcode echo of an allowlisted plugin shortcode; no
  wp:shortcode block remains in vanilla patterns.
- requires-2: Site Builder MCP validator allows only that
  exact echo shape in patterns; every other PHP, wp:html,
  unknown shortcode or call shape is still refused.
- ensures-1: smoke derived price passes; QA home-hero-search,
  home-destinations-plans and home-priced-fineprint pass in
  mobile, tablet and desktop, light and dark, with screenshots.
- invariants-1: dry-run ON, live parked, test2 only, published
  data only, old theme parked, DESIGN.md followed.
- failure-1: raw shortcode text on any checked page fails
  smoke and QA; post-merge failure rolls back or repairs
  forward in a new story, never called Done.
- forbidden-1: weakening smoke, QA, CI, MCP allowlist or
  verdict gates; arbitrary PHP in patterns; touching live,
  money or secrets.
| requires-1 | test:tests/test_story118_shortcode_patterns.py::test_patterns_echo_allowlisted_shortcodes |
| requires-2 | test:tests/test_story118_shortcode_patterns.py::test_mcp_validator_exact_echo_only |
| ensures-1 | qa:home-hero-search home-destinations-plans home-priced-fineprint |
## Ask Check Decide Save Pick
Story ask: render pattern shortcodes on test2 at exact head?
- ASK: exact head and story named, policy/gates.json.
- CHECK: CI, smoke, QA screenshots and clicks, reviewer and
  security verdicts on the exact head; unknown never PASS.
- DECIDE: PASS merge, FAIL repair, PARK decision, DISCARD rewrite.
- SAVE: DEF-077, this contract, regression test, QA evidence.
- PICK: next ready story only after Save; no idle line.
