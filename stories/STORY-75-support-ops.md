# Story 75 — Support operations admin view (issue #113, DEF-036)
Risk: high (admin surface, personal data on tickets, claim storage).
Approval: builder does not merge or apply the policy label; green
auto-approve stays with the coordinator lane after independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Audit (main 3237647): support and chatbot tickets (Stories 19/74)
are private posts titled "Support ticket: {topic}" with message,
contact email, consent and source in the content, and no status or
category meta. Delete-account tickets (Story 65) are the only ones
with _chilly_ticket_status=pending, category and user-id meta, and
their chilly_delete_request_{user_id} claim row (value updated to
the ticket id after insert) is never cleared by anything, so one
request blocks that user from ever requesting again. There is no
admin inbox at all: support cannot list, filter or resolve tickets
except by hunting private posts. That gap is DEF-036, next after
DEF-035 verified on main. Helper-only: pure decision helpers plus
the smallest admin wiring, reusing the existing ticket store and
claim name; no new endpoint family, table or ticket system.
- requires-1: an administrator (manage_options) on the test2 host
  sees a Support inbox listing private support tickets (title
  prefix checked) bounded to 50 newest, with a pending, resolved
  or all status filter; legacy tickets with no status meta count
  as pending, only explicit resolved meta counts as resolved, and
  new support tickets now record status pending and category
  general so the filter is exact going forward.
- requires-2: the inbox and resolve action are admin-only in depth:
  menu capability manage_options, render and resolve re-check
  capability and test2 host and fail 403 with no ticket data, no
  shortcode, no nopriv handler, no AJAX or REST surface.
- ensures-1: resolve is POST with a per-ticket nonce; it marks the
  ticket resolved first, appends an audit note (admin id, UTC
  time, claim outcome) as ticket meta, and is idempotent: resolving
  an already-resolved ticket adds no duplicate status change and
  only retries claim clearing.
- ensures-2: for a delete-account ticket, resolve clears the claim
  safely: only when the claim value is exactly that ticket id, by
  compare-and-delete on name and value together. A claim pointing
  elsewhere, or unknown storage, is kept and the fixed redirect
  state says resolved-claim-kept; a missing claim is already-clear.
  Clearing lets the user request again; it deletes no account.
- ensures-3: no email is sent by listing or resolving, and the list
  shows topic, category, status, date and audit note only; contact
  details stay inside the private ticket, never in the list, a
  URL, a redirect (fixed state word only) or any public surface.
- invariants-1: test2 only, dry-run ON, live parked, unknown never
  PASS, no secret values in code, logs or records, skipped deploy
  is not Done; existing support, chatbot and delete-request flows
  unchanged apart from the two meta rows on new tickets.
- failure-1: non-admin, wrong host, bad nonce, non-POST, unknown
  ticket or non-ticket post all fail closed with no state change;
  claim mismatch or storage error keeps the claim for a human to
  inspect rather than guessing. Rollback is reverting this story
  and redeploying previous main; tickets and audit meta stay
  private and harmless, and any claim already cleared simply lets
  that user request again.
- forbidden-1: email sending, account deletion, unconditional or
  foreign claim deletion, personal data in list, URL or public
  page, a second ticket store, secrets, live changes, builder
  self-labelling or merging.
| requires-1 | test:tests/test_story75_support_ops.py::test_admin_only_inbox_and_filter |
| requires-2 | test:tests/test_story75_support_ops.py::test_admin_only_inbox_and_filter |
| ensures-1 | test:tests/test_story75_support_ops.py::test_resolve_decision_and_nonce |
| ensures-2 | test:tests/test_story75_support_ops.py::test_claim_cleared_safely |
| ensures-3 | test:tests/test_story75_support_ops.py::test_audit_note_no_email_no_personal_public |
| invariants-1 | test:tests/test_story75_support_ops.py::test_qa_locked_clause_and_defect |
| failure-1 | test:tests/test_story75_support_ops.py::test_resolve_decision_and_nonce |
| forbidden-1 | test:tests/test_story75_support_ops.py::test_audit_note_no_email_no_personal_public |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 75.
Story ask: does Story 75 give an admin-only support inbox with a
status filter and a resolve action that audits the ticket and
clears a delete-request claim only when it points at that ticket,
sending no email and exposing no personal data publicly, at the
exact head?
- ASK: each gate names its question, who is asked, Story 75, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-036 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
QA clause: support-ops-locked added in qa-uiux/run.mjs before the
existing delete-request-logged-out clause, asserted in all 4 views
(desktop and mobile, light and dark): logged out, the support
inbox admin URL lands on login with no inbox marker, no resolve
input, no ticket title or contact line, and no horizontal
overflow. The QA clause never logs in, resolves or creates a
ticket. Unknown never PASS.
