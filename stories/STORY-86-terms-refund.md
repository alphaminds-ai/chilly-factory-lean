# Story 86 — Checkout terms tick-box and refund request (DEF-047, issue #136)
Risk: high (support handler, forms, ticket meta).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked weekend decisions excluded.
Audit: Saily items 61 and 80. Checkout had no terms tick-box.
Refund was only a support topic, no structured request flow.
That is DEF-047.
- requires-1: checkout shows a terms tick-box, unchecked by
  default and required, linking Terms and Refund policy.
- requires-2: ticking the box never enables payment on this
  dry-run staging site; the pay button stays disabled.
- ensures-1: refund policy page shows a structured refund
  request form: email, optional order reference, allowlisted
  reason, message and consent, reusing the support nonce,
  honeypot, shared rate limit and private ticket store, with
  refund category recorded.
- ensures-2: the form says plainly it sends a request for
  assessment, does not approve or pay a refund, and staging
  takes no payment to refund. No order lookup is done.
- invariants-1: dry-run ON, live parked, test2 only, no money
  movement, no secrets, unknown never PASS.
- failure-1: invalid reason, bad order reference, missing
  consent or honeypot rejects the ticket; nothing is stored.
  Rollback is reverting this story.
- forbidden-1: pre-ticked box, enabling payment, promising a
  refund, collecting payment secrets, weakening QA clauses.
| requires-1 | test:tests/test_story86_terms_refund.py::test_terms_tick_box |
| requires-2 | test:tests/test_story86_terms_refund.py::test_ticking_never_enables_payment |
| ensures-1 | test:tests/test_story86_terms_refund.py::test_refund_request_form |
| ensures-2 | test:tests/test_story86_terms_refund.py::test_refund_honesty_and_validation |
| invariants-1 | test:tests/test_story86_terms_refund.py::test_terms_tick_box |
| failure-1 | test:tests/test_story86_terms_refund.py::test_refund_honesty_and_validation |
| forbidden-1 | test:tests/test_story86_terms_refund.py::test_ticking_never_enables_payment |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 86.
Story ask: does Story 86 add the terms tick-box and refund
request flow on test2 without money movement, at exact head?
- ASK: each gate names its question, who is asked, Story 86, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-047 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
