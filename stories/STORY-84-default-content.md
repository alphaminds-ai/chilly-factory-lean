# Story 84 — Default content published (DEF-045, issue #132)
Risk: standard (one-time draft of exact default content).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Audit: Bug Hunter 2026-12-22 found /hello-world/,
/sample-page/ and /category/uncategorized/ answering 200 on
test2. That is DEF-045, after DEF-044.
- requires-1: exact default slug and title pairs hello-world
  and sample-page move from publish to draft once, test2 only.
- requires-2: the uncategorized category archive answers 404.
- ensures-1: edited content with any other title is never
  touched, nothing is deleted, the move is reversible.
- ensures-2: QA proves all three routes 404 with no default
  titles, mobile/desktop light/dark.
- invariants-1: dry-run ON, live parked, test2 only, no
  money, secrets, payment or provisioning.
- failure-1: missing default content is a no-op and the
  once-flag still records. Rollback is reverting this story
  and republishing the drafts by hand if ever wanted.
- forbidden-1: deleting content, drafting edited pages,
  weakening any gate.
| requires-1 | test:tests/test_story84_default_content.py::test_exact_defaults_drafted_once |
| requires-2 | test:tests/test_story84_default_content.py::test_uncategorized_404 |
| ensures-1 | test:tests/test_story84_default_content.py::test_edited_content_untouched |
| ensures-2 | test:tests/test_story84_default_content.py::test_qa_default_content_clause |
| invariants-1 | test:tests/test_story84_default_content.py::test_no_deletes |
| failure-1 | test:tests/test_story84_default_content.py::test_exact_defaults_drafted_once |
| forbidden-1 | test:tests/test_story84_default_content.py::test_no_deletes |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 84.
Story ask: does Story 84 unpublish default WordPress content
on test2 without touching edited content, at the exact head?
- ASK: each gate names its question, who is asked, Story 84, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-045 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
