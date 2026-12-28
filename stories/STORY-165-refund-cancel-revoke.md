# Story 165: refund/cancel/revoke dry-run

Issue 256. Ready 2026-12-27 20:37 Asia/Dubai, after Story
164 merged. Sohail approved the cloned repo build on
2026-12-28 23:22 Asia/Dubai, recorded on issue 256; the
wait from 2026-12-27 20:38 to 2026-12-28 23:22 Asia/Dubai
is Sohail-decision wait and is excluded from the measured
lead clock. Dry-run ON, test2 only, live chilly.red parked
and untouched. No real refund, payment, payout,
provisioning, supplier order or external payment rail.
Fixture proof is not live supplier proof.

Current truth: Story 155 journals are append-only and
balanced, Story 156 wallet moves money through one checked
service, Story 157 booking reserves, captures or releases
exactly once, and Story 164 provisioning claims a booking
exactly once against a fixture adapter. Nothing yet
cancels an unused booking as a named action, refunds a
captured booking, or revokes a provisioned reference, so
those outcomes have no single record, no idempotency
claim and no audit trail of their own.

## Contract
- Cancel an unused reserved booking releases the wallet
  hold and inventory exactly once, with balanced journal
  and audit evidence. The release is delegated to the
  Story 157 booking service under a deterministic
  per-booking key; this story never duplicates its money
  logic. A Story 165 claim row is written before the
  delegation, so a crash between the release and the
  record finalises on retry instead of releasing twice.
  Replay returns the first result and moves nothing again.
- Refund a captured booking credits the owner wallet the
  exact original captured amount exactly once, in one
  transaction: conditional wallet credit, one balanced
  reversal journal whose legs leave revenue and return to
  the wallet, the journal naming the capture journal it
  reverses, old-ledger mirror, booking state, action row
  and audit row. No external payment rail is called.
- Revoke a fixture-provisioned reference changes state
  only: the Story 165 action record is the revocation
  record, the Story 164 attempt row is never rewritten,
  no supplier is called, no activation secret is exposed,
  and a duplicate revoke is safe and moves no money.
- Idempotency: same key and same payload replays the
  first result; same key with a different operation,
  booking, amount or actor payload is refused as mismatch
  and moves nothing. One applied action per booking and
  operation is unique in the database.
- Refusals move nothing and are explicit: wrong owner,
  already refunded, already cancelled, booking revoked,
  used or provisioned booking where refund is not allowed,
  released booking, not-captured booking, unknown booking,
  amount that does not equal the booking amount,
  non-integer or non-positive amount, and currency other
  than USD.
- Money conservation: wallet balance equals the journal
  wallet sum and the old-ledger sum after cancel, refund,
  replay and refusal cases. No negative wallet, no double
  credit, no double release. Integer cents, USD only;
  browser amount, balance or status is never trusted.
- Authorisation is the wallet owner in an owner role or
  an administrator with manage_options, checked at the
  service boundary and again against the booking owner
  under the booking row lock. No public trigger: no REST
  route, no AJAX, no form. The service refuses any host
  except test2.
- Redaction is by allowlist: only a fixed-shape
  non-secret fixture reference and a fixed reason code are
  copied out. Secret, cost and activation fields, nested
  or renamed, never reach a stored record, audit row,
  log, customer, partner, public or language-model
  surface, because every result is built by the same
  allowlisted public view.
- Audit trail is append-only: one row per claim, applied
  action, duplicate and refusal with action, booking,
  wallet, actor, operation, amount, journal and the
  idempotency key. Migration is versioned and idempotent
  on repeat load; downgrade proof drops shadow tables
  from the same DDL, deploy rollback is a revert and old
  code ignores the new tables.
- Limits, stated plainly: refund here is a dry-run wallet
  credit on test2, not a payment-rail refund; a refunded
  booking does not restock sold inventory, because a
  captured eSIM quantity stays sold; revoke records
  revocation in this story's table only and does not
  un-provision anything at a supplier, because no live
  supplier exists in dry-run; a reserved booking that was
  provisioned by fixture is treated as used and can only
  be revoked, never cancelled or refunded.

## Evidence
- Unit: tests/test_story165_refund_cancel_revoke.py in
  tests/run.py, executing the PHP core for request
  validation, the authorisation matrix, the eligibility
  state machine, refund legs and journal kind, payload
  hash binding, deterministic cancel key, effective
  state, and secret, cost and activation redaction
  across every view.
- Test2 proof marker data-refund-cancel-proof asserted
  by staging smoke: cancel, refund, revoke, duplicate
  replays, crash-after-release recovery (a hand-written
  claimed row plus a completed delegated release finalises
  as applied on retry), refusals, wrong-owner refusal,
  invalid shapes, mismatches, money conservation, booking
  row lock race, redaction, migration repeat and
  downgrade shadow drop.
- Independent reviewer and security verdicts on the exact
  head, green checks (php-wpcs-and-unit,
  preview-screenshots), maximum two repair rounds. No
  merge or label by the builder.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 165.
Story ask: does Story 165 add dry-run refund, cancel and
revoke on test2 at exact head that releases a reserved
booking exactly once through the Story 157 service,
refunds a captured booking exactly once with a balanced
reversal journal, and revokes a fixture-provisioned
reference as state only, without any real refund, payment
rail or supplier call?
- ASK: each gate names question, who, Story 165, head.
- CHECK: CI, reviewer, security, smoke proof exact head, stale
  or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, proof marker values, no secrets.
- PICK: owner merges and deploys test2 only on Sohail decision,
  else repair, next, park or discard.
