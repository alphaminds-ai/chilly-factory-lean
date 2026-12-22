# Story 88 — About and what-is-eSIM pages (DEF-049, issue #140)
Risk: standard (two read-only pages via parity pattern).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. Parked weekend decisions excluded.
Audit: Saily coverage item 13. No /about/ or /what-is-esim/
page existed in the plugin or theme. That is DEF-049.
- requires-1: /about/ and /what-is-esim/ are created by
  chilly_parity_pages, test2 host gated, idempotent, and an
  existing edited page is never overwritten.
- requires-2: what-is-eSIM explains in plain English an
  embedded SIM with no physical card, general QR or manual
  install, and links the compatibility check.
- ensures-1: both pages state staging dry-run honesty: this
  site takes no payment and provisions no eSIM. No company,
  customer, rating or coverage fact is invented, no personal
  email is shown, no catalogue count or price is hardcoded.
- ensures-2: the plan fine print decides data, validity,
  hotspot and fair-use limits; unknown is never promised.
  Pages link destinations, help and install.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, existing parity pages unchanged.
- failure-1: off test2 host nothing is created. Rollback is
  reverting this story; created pages stay until removed.
- forbidden-1: invented facts, promised hotspot or coverage,
  personal email, weakening QA clauses.
| requires-1 | test:tests/test_story88_about_esim.py::test_parity_pages_created |
| requires-2 | test:tests/test_story88_about_esim.py::test_what_is_esim_plain_english |
| ensures-1 | test:tests/test_story88_about_esim.py::test_staging_honesty_no_invented_facts |
| ensures-2 | test:tests/test_story88_about_esim.py::test_fine_print_decides_and_links |
| invariants-1 | test:tests/test_story88_about_esim.py::test_parity_pages_created |
| failure-1 | test:tests/test_story88_about_esim.py::test_parity_pages_created |
| forbidden-1 | test:tests/test_story88_about_esim.py::test_staging_honesty_no_invented_facts |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 88.
Story ask: does Story 88 serve honest plain English
/about/ and /what-is-esim/ pages on test2, at exact head?
- ASK: each gate names its question, who is asked, Story 88, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-049 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
