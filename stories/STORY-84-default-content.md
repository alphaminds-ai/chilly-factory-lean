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
# Coverage recount 2026-12-22 — Saily 128, no duplicates

Ask: how much of the Saily 128 list is truly complete on
test2, what is partial, missing, or parked for weekend
decisions? Check: stories merged to Story 83, QA evidence,
live test2 probes. Decide: only truly needed new stories are
proposed; duplicates counted once as rows but built once.
Save: this file. Pick: Story 84 bug repair first.

## Counts (rows, total 128)

- Complete: 30 — 2, 4, 5, 17, 18, 21, 23, 26, 27, 29, 30,
  31, 40, 42, 47, 50, 60, 83, 84, 85, 93, 94, 101, 103,
  104, 105, 106, 109, 110, 113.
- Partial: 36 — 1, 3, 6, 7, 13, 15, 19, 20, 24, 25, 28,
  34, 36, 37, 38, 41, 51, 54, 61, 65, 66, 73, 79, 80, 81,
  82, 87, 88, 89, 91, 96, 97, 102, 111, 114, 116.
- Missing, buildable without a decision: 4 — 12 blog and
  guides index, 32 and 55 coupon display and code (one
  system, dry-run), 52 marketing email choice.
- Parked for weekend decisions: 58 — 8, 9, 10, 11, 14, 16,
  22, 33, 35, 39, 43, 44, 45, 46, 48, 49, 53, 56, 57, 58,
  59, 62, 63, 64, 67, 68, 69, 70, 71, 72, 74, 75, 76, 77,
  78, 86, 90, 92, 95, 98, 99, 100, 107, 108, 112, 115,
  117, 118, 119, 120, 121, 122, 123, 124, 125, 126, 127,
  128. These need payment provider, provisioning, supplier
  rules, social providers, app, subscription, phone number,
  security product, credits, shared or gift plans, creators,
  student check, or the paused Tandav business track.

Honest meaning: 100 percent coverage is not complete. The
no-decision shop, account, help and legal surface is mostly
built and QA-proven. Money, provisioning and product
decisions are the parked remainder, by Sohail instruction.

## Truly needed new stories, in order

1. Story 84 default content bug (DEF-045, building now).
2. Checkout terms tick-box plus refund request flow
   (items 61 and 80, partial to complete).
3. Search wrong-spelling help (item 3).
4. About and what-is-eSIM page (item 13).
5. Accessibility audit fixes (item 24).
6. Activation deadline date from fine print (item 41),
   only where supplier data states the rule.
7. Refer-a-friend public landing (item 114) and affiliate
   application finish (item 116).
8. Coupon dry-run (items 32 and 55, one system), marketing
   choice (52), blog and guides index (12).

No other new story is needed before weekend decisions.
Unknown stays unknown: login-only Saily pages were never
seen, supplier rules for items 88, 90 and 95 are unconfirmed.
