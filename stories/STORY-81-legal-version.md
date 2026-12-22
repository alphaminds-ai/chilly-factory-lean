# Story 81 — Legal pages version and date (DEF-042, issue #126)
Risk: standard (read-only content filter, no writes).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Audit: Saily coverage item 113. On 2026-12-22 the test2 terms,
privacy, refund and cookies pages showed no visible version or
last-updated date. That gap is DEF-042, next after DEF-041.
- requires-1: terms, privacy-policy and refund-policy pages
  show a visible version line with the page record's own
  last-modified date in YYYY-MM-DD form.
- requires-2: the cookies page shows the same version line
  with date unknown stated plainly, because it has no page
  record; no date is ever invented.
- ensures-1: a missing or malformed date normalises to
  unknown; the line is added once only, escaped, and only on
  the named legal slugs on the test2 host in the main loop.
- ensures-2: QA proves the version line on terms and cookies
  in mobile/desktop light/dark with no overflow.
- invariants-1: dry-run ON, live parked, test2 only, no
  legal wording changed, no writes, no money or secrets.
- failure-1: any other page, host or query context returns
  content unchanged. Rollback is reverting this story.
- forbidden-1: invented dates or legal text, duplicate lines,
  weakening any gate.
| requires-1 | test:tests/test_story81_legal_version.py::test_legal_pages_show_version_and_date |
| requires-2 | test:tests/test_story81_legal_version.py::test_cookies_date_unknown_plain |
| ensures-1 | test:tests/test_story81_legal_version.py::test_malformed_date_unknown_once_only |
| ensures-2 | test:tests/test_story81_legal_version.py::test_qa_legal_version_clause |
| invariants-1 | test:tests/test_story81_legal_version.py::test_no_writes_or_wording_change |
| failure-1 | test:tests/test_story81_legal_version.py::test_malformed_date_unknown_once_only |
| forbidden-1 | test:tests/test_story81_legal_version.py::test_no_writes_or_wording_change |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 81.
Story ask: does Story 81 show a truthful version and date on
the legal pages on test2, at the exact head?
- ASK: each gate names its question, who is asked, Story 81, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-042 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
