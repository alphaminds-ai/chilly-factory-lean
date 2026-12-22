# Story 106 — Country flags (DEF-067, issue #162)
Risk: standard (theme display, search dropdown, QA clause,
tests, defect register; no auth, money, secret, endpoint or
dry-run change). Policy deviation: policy/defects.json gains
DEF-067, so the policy-approved label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only.
Sohail, 2026-12-22: "Country flags are missing add country
flags." Destination cards, search results and the destination
page showed names only. That gap is DEF-067.
- requires-1: the country code is derived, never hardcoded per
  destination: the WooCommerce country list is matched by the
  published category name, with a two-letter category slug as
  fallback only when that code exists in the same list.
- requires-2: flags show on popular and all destination cards,
  in the search dropdown, and beside the destination page
  title. Each flag has role img and an aria-label naming the
  country, plus the two-letter code as visible text so a
  device without flag emoji still shows a clear badge, never a
  broken image.
- ensures-1: regional, global or unknown destinations get an
  honest globe marker labelled as no country flag; no flag is
  invented for them and no external image is loaded.
- ensures-2: QA flags-106 checks card flags with two-letter
  codes, the Japan search flag, the destination page flag,
  no overflow and theme, mobile and desktop, light and dark,
  with screenshots.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, prices, plans and links unchanged.
- failure-1: a missing flag, missing label or overflow fails
  QA closed naming the view; rollback is reverting this story.
- forbidden-1: hardcoded country lists, external flag images,
  invented flags for regions, weakening QA clauses.
| requires-1 | test:tests/test_story106_country_flags.py::test_code_derived_from_woocommerce |
| requires-2 | test:tests/test_story106_country_flags.py::test_flags_on_cards_search_destination |
| ensures-1 | test:tests/test_story106_country_flags.py::test_unknown_fallback_honest |
| ensures-2 | test:tests/test_story106_country_flags.py::test_qa_and_defect_recorded |
| invariants-1 | test:tests/test_story106_country_flags.py::test_flags_on_cards_search_destination |
| failure-1 | test:tests/test_story106_country_flags.py::test_qa_and_defect_recorded |
| forbidden-1 | test:tests/test_story106_country_flags.py::test_unknown_fallback_honest |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 106.
Story ask: does Story 106 show honest country flags on cards,
search and destination pages on test2, at exact head?
- ASK: each gate names its question, who is asked, Story 106, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids and DEF-067 with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
