# Story 168: customer usage summary and top-up request dry-run

Issue 265. Ready 2026-12-31 (Asia/Dubai), after Story 167
merged. Dry-run ON, test2 only, live chilly.red parked and
untouched. No real payment, provisioning, supplier order,
refund or payout. No supplier call.
Fixture proof is not live supplier proof.

Current truth: Story 156 gives one USD prepaid wallet per
user with a held-money view, and Story 157 booking orders
record captured usage against that wallet. Nothing yet
gives a customer a usage summary (available balance, held
money, captured count and captured total) or a way to ask
for a top-up that an administrator approves before any
money moves. This story is that summary and that request.

## Contract
- Summary is read only and existing sources only: the
  available balance from the Story 156 wallet row, held
  money as the sum of held Story 156 holds, and captured
  usage as the count and sum of captured Story 157 booking
  orders for that wallet. A summary appends no audit.
- Summary access is checked server-side: an administrator
  role with manage_options exactly true, or the wallet
  owner themself in a wallet owner role (customer,
  reseller, affiliate or subscriber). Every other actor
  and an anonymous actor are forbidden and see only zeroed
  fields. Test2 host gate like sibling stories.
- A top-up request is not money: creating one credits
  nothing. Only the wallet owner themself may create a
  request for their own wallet; an administrator creating
  for someone else is forbidden, because administrators
  only approve.
- Create validation is in the pure core: a real positive
  integer amount in cents, at most USD 10,000 per request
  (1000000 cents), USD only, a positive integer owner and
  an idempotency key in the wallet service key shape.
  Float, string and bool amounts never pass.
- Requests carry one state from pending, approving,
  approved, cancelled and expired. A pending request
  expires seven days after creation; approving a pending
  request past its expiry moves it to expired and refuses
  the approval.
- Approval is administrator only (administrator role with
  manage_options exactly true); the owner can never
  approve their own top-up. Approval claims the request
  (pending to approving), then credits the wallet through
  the Story 156 wallet service under the deterministic
  idempotency key built as story168-topup- plus the
  request id, so an approval credits exactly once: an
  applied or duplicate credit settles the request as
  approved with that journal id; any other credit outcome
  moves the request back to
  pending and fails, an already approved request returns
  duplicate with no second credit, and a cancelled or
  expired request is refused.
- Cancel is the owner themself in an owner role, or an
  administrator, and only a still pending request can
  become cancelled; every other stored state is refused.
- The unique idempotency key settles create replays: the
  same key with the same payload returns the first request
  as a duplicate, and the same key with a different
  payload is a mismatch. The payload hash is the core
  sha256 over the owner, amount and currency.
- Fields are allowlist only in the request view: request
  id, wallet owner id, amount, currency, state, journal
  id, idempotency key and the created, updated and expiry
  timestamps (shape-validated). Never output: secrets,
  supplier cost, activation data, raw payloads, the
  payload_hash field, or customer private data beyond the
  owner id (no email). An unknown stored state yields an
  empty state in the view.
- Every create, cancel and approve outcome appends one
  insert-only audit row to this story's own audit table
  (applied state, duplicate, mismatch, invalid, forbidden,
  cancelled, refused, expired, approved or failed). The
  proof's expected audit count for its fixture wallet is
  16, derived in the proof docblock from its exact
  sequence of audited outcomes.
- No public trigger: no REST, AJAX or form for the
  summary, create, cancel or approve paths; the only
  boundary is the internal service functions and their
  current-user wrappers, like Stories 156 to 167.
- Proof follows the sibling test2 proof marker pattern
  with counts proven against seeded fixture rows, run
  through the existing deploy smoke. Proof is
  failure-safe (Story 166 lesson): the wrapper guards the
  proof, any error records diagnostics in the proof
  record and never breaks the site, and a failed proof
  is retryable because only a record with complete = 1
  makes later loads skip the proof; there is no truthy
  failed option blocking a retry.
- Limits, stated plainly: this is a dry-run on test2 with
  fixture proof only; no real payment is collected for a
  top-up, no real money moves outside the dry-run wallet
  service, and no provisioning, payout or supplier order
  is proven or attempted.

## Evidence
- Unit: tests/test_story168_customer_topup.py in
  tests/run.py discovery, executing the PHP core for the
  authorisation matrix (summary, approve, cancel),
  validateCreate (amount types, zero, negative, cap,
  currency and key), payload hash stability and
  difference, expiry, the allowlist request view with an
  unknown state dropped, and create/drop SQL table-name
  guards; plus a WP-layer execution fixture
  (tests/run-story168-wp-layer.php) that runs the real
  plugin under stubs and asserts the proof completes and
  a direct create and approve sequence credits exactly
  once.
- Test2 proof marker data-topup-proof asserted by
  staging smoke: summary balance 8000, held 2000,
  captured 2 / 4500, created with no credit, duplicate,
  mismatch, 4 invalid, 4 forbidden, approved balance
  13000, approve duplicate with no second credit,
  cancelled, 2 refused, expired, redaction, audit 16,
  migration repeat and downgrade shadow drop.
- Independent reviewer and security verdicts on the exact
  head, green checks (php-wpcs-and-unit,
  preview-screenshots), maximum two repair rounds. No
  merge or label by the builder.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 168.
Story ask: does Story 168 add a customer usage summary and
a top-up request flow on test2 at exact head that reads
balance, held money and captured usage from the existing
wallet and booking tables, lets only the owner create a
request that credits nothing, lets only an administrator
approve it with exactly one wallet credit through the
wallet service, lets the owner or an administrator cancel
a pending request, expires pending requests after seven
days, audits every create, cancel and approve outcome,
and exposes allowlist fields only, without any real
payment, provisioning or supplier call?
- ASK: each gate names question, who, Story 168, head.
- CHECK: CI, reviewer, security, smoke proof exact head, stale
  or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, proof marker values, no secrets.
- PICK: owner merges and deploys test2 only on Sohail decision,
  else repair, next, park or discard.
