# Story 29 — Pretty destination slugs and redirects
Approval: green auto-approve, exception money/live/secrets/big.
Dry-run ON, live parked, test2 only. Risk: standard
Audit (main 74557c3): slug is supplier locationCode (ae, jp, eu-31); links
derive via get_term_link, cart uses product IDs. 226 codes,
15 names repeat across codes (regional, e.g. Austria AT/EU-31/33/35):
name slug alone collides; code-slug identity would duplicate terms.
- requires-1: slug from live category name (sanitize_title); no
  hardcoded country list.
- ensures-1: plain code gets clean name slug, same-name regional
  terms get name-code, deterministic any sync order; identity in
  term meta (location code, old slug), re-sync never duplicates.
- ensures-2: old code slug 301s to pretty URL; unknown slug honest
  404; never on live page, cart, checkout or non-GET.
- ensures-3: search/list keep working: get_term_link links, index
  keyed by slug (duplicate names keep own count/price), exact-name
  search prefers plain country, index transient flushed.
- invariants-1: cart/checkout untouched (product IDs), dry-run on,
  nothing invented, merged or deleted.
- forbidden-1: hardcoded countries, live changes, payment.
- failure-1: idempotent two-phase (temp slug) migration; partial
  failure leaves flag unset, retries; rollback = revert story.
| requires-1 | test:tests/test_story29_pretty_slugs.py::test_no_hardcoded_countries |
| ensures-1 | test:tests/test_story29_pretty_slugs.py::test_allocation_deterministic_no_duplicates |
| ensures-2 | test:tests/test_story29_pretty_slugs.py::test_old_slug_redirect_guards |
| ensures-3 | test:tests/test_story29_pretty_slugs.py::test_search_and_list_use_pretty_links |
| invariants-1 | test:tests/test_story29_pretty_slugs.py::test_search_and_list_use_pretty_links |
| forbidden-1 | test:tests/test_story29_pretty_slugs.py::test_no_hardcoded_countries |
| failure-1 | test:tests/test_story29_pretty_slugs.py::test_allocation_deterministic_no_duplicates |
QA clause: pretty-destination-slugs (qa-uiux/run.mjs) readable
links, old code lands on pretty page, mobile/desktop light/dark.
Evidence: red tests, local CI, PR CI, reviewer head, smoke, phone.
