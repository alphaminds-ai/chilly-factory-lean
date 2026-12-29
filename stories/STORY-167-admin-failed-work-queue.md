# Story 167: admin ops failed-work queue dry-run (read-only)

Issue 262. Ready 2026-12-29 (Asia/Dubai), after Story 166
merged. Dry-run ON, test2 only, live chilly.red parked and
untouched. No real payment, provisioning, supplier order,
refund or payout. No supplier call.
Fixture proof is not live supplier proof.

Current truth: Story 164 provisioning attempts record
failed, dead-letter and retryable outcomes with an audit
trail, Story 165 refund, cancel and revoke records carry
refusal outcomes with fixed reason codes, and Story 155
journals are append-only and balanced. Nothing yet gives
an administrator one read-only place to see the failed
work across those services. This story is that read model.

## Contract
- Sources are read only and existing: Story 164 attempts
  in states failed and dead-letter, with retryable shown
  as its own status, and Story 165 actions whose outcome
  was a refusal or a failure (states refused and failed).
  The queue never writes to either source table.
- Ledger reconciliation mismatch count comes from the
  Story 155 ledger only where existing data exposes it
  cleanly. It does not: the ledger exposes no
  reconciliation record and no per-item booking or owner
  linkage for a mismatch, so the count is shown as
  unavailable, never invented, and the reconciliation
  type contributes no items.
- Access is administrator only, checked server-side: an
  administrator role with manage_options exactly true.
  The row owner, a customer, a partner or reseller, every
  other role and an anonymous actor are forbidden.
  Test2 host gate like sibling stories.
- Listing is paginated and filterable by type
  (provisioning / refund-cancel-revoke / reconciliation)
  and by status, in deterministic order: newest first
  with a stable tiebreak (larger id first, then type).
  Page and page size are clamped to bounds.
- Fields are allowlist only: item id, type, status or
  reason code, booking/order id, owner id, attempt count
  where it exists, created and updated timestamps. Reason
  codes come from a fixed vocabulary in the core, never
  free text from stored rows. Never output: secrets,
  supplier cost, activation data, raw payloads, or
  customer private data beyond the owner id (no email).
- Viewing the queue appends one append-only audit view
  event (actor id, timestamp, filters used) to this
  story's own audit table. A view that cannot be audited
  fails closed. Forbidden and invalid views append none.
- No actions: no retry, requeue, refund, cancel or any
  action buttons or endpoints. No REST, AJAX or form:
  the only boundary is the internal service function and
  its current-user wrapper, like Stories 164 to 166.
- Proof follows the sibling test2 proof marker pattern
  with counts proven against seeded fixture rows, run
  through the existing deploy smoke. Proof is
  failure-safe (Story 166 lesson): the wrapper guards the
  proof, any error records diagnostics in the proof
  record and never breaks the site, and a failed proof
  is retryable because only a record with complete = 1
  makes later loads skip the proof; there is no truthy
  failed option blocking a retry.
- Limits, stated plainly: this is a dry-run read model
  on test2 with fixture proof only; no failed work is
  retried, repaired or acted on in this story, and no
  real provisioning, payment or supplier order is proven
  or attempted.

## Evidence
- Unit: tests/test_story167_admin_failed_queue.py in
  tests/run.py discovery, executing the PHP core for
  administrator-only authorisation, filter validation
  and clamping, the fixed reason vocabulary, allowlist
  item views, deterministic ordering, filter and
  pagination bounds, and reconciliation unavailability;
  plus a WP-layer execution fixture
  (tests/run-story167-wp-layer.php) that runs the real
  plugin under stubs and asserts the proof completes and
  a direct administrator view behaves as contracted.
- Test2 proof marker data-failed-queue-proof asserted
  by staging smoke: seeded totals by type, status
  filter, clamped pagination, owner and anonymous
  refusals, redaction, source tables unchanged, audit
  view events, reconciliation unavailable, migration
  repeat and downgrade shadow drop.
- Independent reviewer and security verdicts on the exact
  head, green checks (php-wpcs-and-unit,
  preview-screenshots), maximum two repair rounds. No
  merge or label by the builder.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 167.
Story ask: does Story 167 add an admin-only, read-only
failed-work queue read model on test2 at exact head that
lists Story 164 failed, dead-letter and retryable attempts
and Story 165 refusal and failure records with allowlist
fields and fixed reason codes, appends one audit view
event per administrator view, writes nothing to the source
tables, offers no retry or action, and reports ledger
reconciliation as unavailable rather than inventing it,
without any real payment, provisioning or supplier call?
- ASK: each gate names question, who, Story 167, head.
- CHECK: CI, reviewer, security, smoke proof exact head, stale
  or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, proof marker values, no secrets.
- PICK: owner merges and deploys test2 only on Sohail decision,
  else repair, next, park or discard.
