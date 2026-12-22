# Story 87 — Search wrong-spelling suggestions (DEF-048, issue #138)
Risk: standard (search dropdown script only).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. Parked weekend decisions excluded.
Audit: coverage item 3. A wrong spelling such as Japna gave
no destination at all. That is DEF-048.
- requires-1: with no direct match and at least 3 letters, up
  to 3 live destinations within edit distance 2 are suggested.
- requires-2: suggestions are labelled Did you mean and are
  never silently substituted; the user still chooses.
- ensures-1: direct matches behave exactly as before, exact
  match first, least live price shown.
- ensures-2: nonsense with no near destination still shows
  the honest no-match message.
- invariants-1: destinations derive live, no invented names
  or prices, dry-run ON, unknown never PASS.
- failure-1: empty destination data keeps the updating
  message. Rollback is reverting this story.
- forbidden-1: auto-redirect on a guess, suggesting a
  destination not in the live list, weakening QA clauses.
| requires-1 | test:tests/test_story87_search_fuzzy.py::test_fuzzy_bounded |
| requires-2 | test:tests/test_story87_search_fuzzy.py::test_suggestion_labelled |
| ensures-1 | test:tests/test_story87_search_fuzzy.py::test_direct_match_first |
| ensures-2 | test:tests/test_story87_search_fuzzy.py::test_no_match_honest |
| invariants-1 | test:tests/test_story87_search_fuzzy.py::test_fuzzy_bounded |
| failure-1 | test:tests/test_story87_search_fuzzy.py::test_no_match_honest |
| forbidden-1 | test:tests/test_story87_search_fuzzy.py::test_suggestion_labelled |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 87.
Story ask: does Story 87 suggest near destinations for a
wrong spelling on test2, labelled, at the exact head?
- ASK: each gate names its question, who is asked, Story 87, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-048 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
