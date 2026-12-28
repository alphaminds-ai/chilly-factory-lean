# Story 166: checkout-to-booking bridge dry-run

Issue 259. Ready 2026-12-28 23:44 Asia/Dubai, after Story
165 merged. Dry-run ON, test2 only, live chilly.red parked
and untouched. No real payment, provisioning, supplier
order, payout or refund. No supplier call.
Fixture proof is not live supplier proof.

Current truth: Story 155 journals are append-only and
balanced, Story 156 wallet moves money through one checked
service, Story 157 booking reserves, captures or releases
exactly once, Story 164 provisioning claims a booking
exactly once against a fixture adapter, and Story 165
cancels, refunds or revokes a booking as a named action.
Story 157 still takes amount and product from internal
code only, so nothing yet proves that a WooCommerce
checkout becomes a booking at the price of the published
product at checkout time. This story is that bridge.

## Contract
- Price is derived only from the published WooCommerce
  product at bridge time, read by the WordPress layer into
  a product snapshot the pure core validates: status
  publish, currency USD, positive integer-cent price.
  Draft, unpublished, trashed or unknown products are
  refused and create no booking, no hold and no journal
  entry.
- Quantity is capped by an explicit bounded limit stated
  in code and tests: MAX_QUANTITY is 10 per bridged
  order. Zero, negative, non-integer or over-cap quantity
  is refused and moves nothing.
- Currency is USD only. A product or an order in any
  other currency is refused and moves nothing. Integer
  cents only; browser-supplied amount, price, total or
  status is never trusted.
- The checkout total is recomputed server-side from the
  derived unit price times quantity. Any mismatch with
  the order total is refused and creates no booking hold.
- Exactly one Story 157 booking hold is created per
  WooCommerce order: one bridge row per order is unique
  in the database and claimed before the reserve runs
  under the deterministic per-order bridge key. Replay of
  the same order returns the first booking and never
  creates a second hold, second journal or second debit.
  The same order with a different product, quantity,
  total, wallet or actor payload is refused as mismatch.
- Order state mapping uses existing services only:
  pending order creates the hold through Story 157;
  paid-fixture order captures through Story 157 under a
  deterministic capture key; cancelled order cancels
  through Story 165; refunded order refunds through
  Story 165, each for the exact booking amount read from
  the booking row. No state is set by writing balances or
  journals directly in this story.
- No provisioning trigger beyond the Story 164 dry-run
  queue state, and only where the existing Story 164
  contract allows it: the bridge itself creates no
  provisioning attempt and calls no supplier in any path.
- Owner binding: guest and customer orders bind to the
  order owner only. The actor must be the wallet owner in
  an owner role or an administrator with manage_options,
  checked at the service boundary. A wrong-owner bridge
  is refused and creates no hold. No public trigger: no
  REST route, no AJAX, no form. The service refuses any
  host except test2.
- Audit evidence is append-only and records order id,
  product id, quantity, derived unit price, total,
  booking id and actor for every claim, applied action,
  duplicate and refusal, with secret, cost and activation
  fields redacted by allowlist: every result is built by
  the same allowlisted public view, so those fields can
  never reach a stored record, audit row, log, customer,
  partner, public or language-model surface.
- Money conservation: wallet balance equals the journal
  wallet sum and the old-ledger sum after hold, capture,
  cancel, refund, replay and refusal cases. Migration is
  versioned and idempotent on repeat load; downgrade
  proof drops shadow tables from the same DDL, deploy
  rollback is a revert and old code ignores the new
  tables.
- Limits, stated plainly: this is a dry-run bridge on
  test2 with fixture proof only; paid-fixture is a
  fixture order state, not a real payment; no real
  checkout, payment, provisioning or supplier order is
  proven or attempted.

## Evidence
- Unit: tests/test_story166_checkout_booking_bridge.py in
  tests/run.py discovery, executing the PHP core for
  decimal price conversion, product snapshot validation,
  request and quantity-cap validation, total
  recomputation, the order state mapping, deterministic
  keys, payload hash binding, authorisation, and secret,
  cost and activation redaction across every view.
- Test2 proof marker data-checkout-bridge-proof asserted
  by staging smoke: hold from a published product,
  duplicate replay returning the first booking,
  paid-fixture capture, cancelled-after-capture refusal in
  the Story 165 shape, cancel of a reserved booking,
  refund of a captured booking, draft product refusal,
  over-cap quantity, total mismatch, non-USD product and
  order refusals, wrong-owner refusal, money
  conservation, no provisioning attempt created by the
  bridge, redaction, migration repeat and downgrade
  shadow drop.
- Independent reviewer and security verdicts on the exact
  head, green checks (php-wpcs-and-unit,
  preview-screenshots), maximum two repair rounds. No
  merge or label by the builder.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 166.
Story ask: does Story 166 add a dry-run checkout-to-booking
bridge on test2 at exact head that derives price only from
the published WooCommerce product, recomputes the total
server-side, creates exactly one Story 157 hold per order,
and maps pending, paid-fixture, cancelled and refunded
orders onto the existing Story 157 and Story 165 services,
without any real payment, provisioning or supplier call?
- ASK: each gate names question, who, Story 166, head.
- CHECK: CI, reviewer, security, smoke proof exact head, stale
  or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, proof marker values, no secrets.
- PICK: owner merges and deploys test2 only on Sohail decision,
  else repair, next, park or discard.
