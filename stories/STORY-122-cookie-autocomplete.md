# Story 122 — Vanilla cookie consent and destination autocomplete
Risk: high (public REST endpoint, consent, search interface).
Approval: Sohail 2026-12-22 autocomplete drafts with corrections
in IMPLEMENTATION-NOTES.md; clean native theme; dry-run ON,
live parked, test2 only. Green auto-approve after CI green
plus reviewer and security PASS exact head.
Ask: does vanilla show cookie consent and truthful destination
autocomplete with keyboard, touch and screen reader support?
- requires-1: cookie banner equal Accept/Reject optional,
  48px, reject persists, no optional cookie before choice.
- requires-2: REST chilly/v1/autocomplete caps query 80,
  limit 8, currency allowlist USD with honest refusal for
  others, public fields only, cached destination index with
  catalogue invalidation, exact code/name ranking, zero or
  missing price excluded, least price from full index.
- ensures-1: combobox expanded, active descendant, ArrowDown,
  ArrowUp, Escape, Enter, click, touch, live status, empty
  state, debounced abortable fetch, text nodes only, mobile
  no overflow, floating gap at least 12px, WebMCP declarative
  search attributes, Playwright screenshots all views.
- invariants-1: dry-run ON, live parked, published data only,
  no wholesale or private fields, old theme parked.
- failure-1: QA cookie or autocomplete failure blocks Done;
  repair forward or roll back.
- forbidden-1: weakening QA, auto-purchase, auto-pay,
  auto-provision, invented prices or currency rates.
| requires-1 | qa:cookie-consent |
| requires-2 | test:tests/test_story122_cookie_autocomplete.py::test_endpoint_guards |
| ensures-1 | qa:autocomplete-122 |
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 122.
Story ask: does Story 122 restore consent and truthful
autocomplete on vanilla test2, at exact head?
- ASK: each gate names question, who, Story 122, head.
- CHECK: CI, reviewer, security, Playwright screenshots and clicks evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: DEF-081, verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
Rollback: revert this pull request or redeploy tag
theme-backup-2026-12-22-pre-rebuild to test2 only, smoke again.
