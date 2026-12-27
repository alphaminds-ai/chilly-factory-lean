# Story 164: provisioning worker dry-run

Issue 251. Ready 2026-12-27 04:19 Asia/Dubai, after Story
163 merged. Sohail said Proceed 2026-12-27 20:21 Asia/Dubai,
recorded on issue 251, approving processing the fresh clone
for this story. Dry-run ON, test2 only, live chilly.red
parked and untouched. No real supplier order, provisioning,
payment, payout, refund, QR or email. Fixture adapter only,
no live supplier call or key. Fixture proof is not live
supplier proof.

Current truth: Story 155 journals are append-only and
balanced, Story 156 wallet moves money through one checked
service, Story 157 booking reserves, captures or releases
exactly once, and Story 159 supplier fixtures parse
synthetic catalogue payloads with allowlist redaction.
Nothing yet claims a captured or reserved booking for
provisioning, so a duplicate worker run has no attempt
record to stop it provisioning twice.

## Contract
- The worker claims a captured or reserved booking exactly
  once. One attempt row per booking and one idempotency key
  per booking (derived from the booking id) are unique in
  the database, and duplicate or concurrent runs serialise
  on the booking row lock, then the attempt row lock, so
  they cannot double-provision. A replay returns the first
  attempt result and does not call the fixture again.
- Attempt state machine: pending, claimed, succeeded,
  failed, retryable, dead-letter. Only legal transitions:
  pending and retryable may be claimed; claimed may
  succeed, fail, become retryable or dead-letter, and may
  be reclaimed only after its lease expires. Succeeded,
  failed and dead-letter are terminal.
- The claim commits before the fixture call, so a crash
  after claim leaves a recoverable claimed attempt. Lease
  recovery reclaims it without double-provisioning, and
  completion is fenced by the attempt count, so a stale
  worker cannot overwrite a recovery result.
- Fixture success marks succeeded and stores only a
  non-secret reference. Fixture timeout marks retryable
  until the bounded attempt count (three claims) is spent,
  then dead-letter with reason; a malformed fixture marks
  failed at once. The worker writes no wallet, journal or
  ledger row, so no outcome ever debits, and never debits
  again. No infinite retry.
- Already-provisioned bookings replay the first succeeded
  result as duplicate. Released, cancelled and unknown
  booking states are refused without a new attempt; no
  cancelled booking state exists yet, so refusal fails
  closed by default and the proof simulates one on a
  throwaway booking.
- Wrong owner is refused: the actor must be the wallet
  owner in an owner role or an administrator with
  manage_options, and the booking owner must equal the
  named wallet under the row lock. The WordPress entry
  point derives the actor from the current user and
  capability, never from request data. Admin runs are
  audited with the actor id. No public trigger: no REST
  route, no AJAX, no form. The worker refuses any host
  except test2.
- Redaction is by allowlist: only a fixed-shape non-secret
  reference and a fixed reason code are copied out of a
  fixture payload. Secret, cost and activation fields,
  nested or renamed, never reach a stored record, audit
  row, log, customer, partner, public or language-model
  surface, because every result is built by the same
  allowlisted public view.
- Audit trail is append-only: one row per claim, recovery,
  outcome, duplicate and refusal with attempt, booking,
  wallet, actor, event, state, attempt count, reason and
  the idempotency key. Migration is versioned and
  idempotent on repeat load; downgrade proof drops shadow
  tables from the same DDL, deploy rollback is a revert and
  old code ignores the new tables.
- Limits, stated plainly: the fixture adapter is synthetic
  and proves nothing about a real supplier shape, price,
  coverage or activation; success stores a fixture
  reference only and delivers no eSIM, QR or email; the
  booking state does not change on provisioning success;
  a reserved booking can still be released after a
  succeeded attempt, and refund of a provisioned booking
  is a later story; lease recovery depends on a later
  worker run, no scheduler is wired in this story.

## Evidence
- Unit: tests/test_story164_provisioning_worker.py in
  tests/run.py, executing the PHP core for request
  validation, the authorisation matrix, state transitions,
  lease expiry, retry bound to dead-letter, timeout and
  malformed outcomes, released and cancelled refusal, and
  secret, cost and activation redaction across every view.
- Test2 proof marker data-provisioning-worker-proof
  asserted by staging smoke: success, duplicate replay,
  timeout retries, dead-letter, malformed failure, released
  and cancelled refusal, wrong-owner refusal, claimed
  duplicate, crash-after-claim recovery, admin run, booking
  row lock race, redaction, no wallet debit, migration
  repeat and downgrade shadow drop.
- Independent reviewer and security verdicts on the exact
  head, green checks (php-wpcs-and-unit,
  preview-screenshots), maximum two repair rounds. No merge
  or label by the builder.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 164.
Story ask: does Story 164 add a dry-run provisioning worker
on test2 at exact head that claims a booking exactly once,
recovers from a crash after claim, bounds retries to
dead-letter and redacts secret, cost and activation fields,
without any live supplier call, order or debit?
- ASK: each gate names question, who, Story 164, head.
- CHECK: CI, reviewer, security, smoke proof exact head, stale
  or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, proof marker values, no secrets.
- PICK: owner merges and deploys test2 only on Sohail decision,
  else repair, next, park or discard.
