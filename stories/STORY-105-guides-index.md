# Story 105 — Guides index page (DEF-066, issue #160)
Risk: standard (read-only theme page, footer link, QA clause,
tests, defect register, metrics rows; no auth, money, secret,
endpoint or dry-run change). Policy deviation:
policy/defects.json gains DEF-066, so the policy-approved
label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. Parked weekend decisions excluded.
Audit: Saily coverage item 12 (blog/guides index) was missing
buildable. Guides already exist at /what-is-esim/,
/compatibility/, /install/ and /hotspot-guide/, but no single
/guides/ page links them, so a customer must already know each
address. That gap is DEF-066. No blog is built and no article
is invented; this is an index of guides that already exist.
Metering save: metrics.csv gains rows for Stories 93, 94, 95,
96, 98, 100, 101, 102, 103 and 104. Lead is pull request
created to merged minutes from GitHub (93: 5.32, 94: 19.32,
95: 5.28, 96: 11.32, 98: 17.02, 100: 13.43, 101: 19.93,
102: 5.0, 103: 10.75, 104: 4.25). Active, wait, tokens,
human minutes, first-pass, rework, gate catches and escapes
stay unknown, never invented. Stories 97 and 99 do not exist.
- requires-1: /guides/ is served by the theme with no database
  page needed, like /install/, and the footer Support column
  links to it.
- requires-2: the index links only guides that already exist:
  what an eSIM is, phone compatibility, install, hotspot and
  dual SIM, plus support. No invented article, fact, price,
  rating, carrier or coverage claim, and no personal email.
- ensures-1: the page states staging dry-run honesty: this
  site takes no payment and provisions no eSIM, and the plan
  fine print decides data, validity, hotspot and fair use.
- ensures-2: QA guides-index-105 checks status 200, heading,
  every guide link, dry-run honesty, no overflow and theme on
  mobile and desktop in light and dark, with a screenshot.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, existing guides and QA clauses unchanged.
- failure-1: if /guides/ or any guide link is missing, QA
  fails closed naming the view; rollback is reverting this
  story, no data is written.
- forbidden-1: invented blog content or facts, external links,
  promised hotspot or coverage, personal email, weakening QA.
| requires-1 | test:tests/test_story105_guides_index.py::test_guides_page_served |
| requires-2 | test:tests/test_story105_guides_index.py::test_links_only_existing_guides |
| ensures-1 | test:tests/test_story105_guides_index.py::test_honesty_no_invented_facts |
| ensures-2 | test:tests/test_story105_guides_index.py::test_qa_and_defect_and_metrics |
| invariants-1 | test:tests/test_story105_guides_index.py::test_guides_page_served |
| failure-1 | test:tests/test_story105_guides_index.py::test_qa_and_defect_and_metrics |
| forbidden-1 | test:tests/test_story105_guides_index.py::test_honesty_no_invented_facts |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 105.
Story ask: does Story 105 serve an honest /guides/ index of
the guides that already exist on test2, at exact head?
- ASK: each gate names its question, who is asked, Story 105, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-066 and metrics rows with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
