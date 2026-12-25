# Story 157: dry-run order and inventory booking

Backend audit 2026-12-24 risk order, after Story 156 wallet
service. Sohail approved processing 2026-12-25 08:59 Asia/Dubai:
process clone, run tests and git, dry-run test2 only, live
parked. No real payment, provisioning, payout, refund to a
payment rail, or supplier order. No supplier cost or key is
read or shown. This story adds the smallest safe booking
service on the Story 155 journal and Story 156 wallet:
reserve, then capture or release exactly once, with inventory
that cannot oversell. Checkout wiring is a later story.

Current truth: one USD wallet per user with credit, debit,
hold, release and refund; holds have no capture and no expiry;
journals are append-only, balanced and idempotent; no booking
or inventory table exists, so nothing yet ties a wallet hold
to an order or a quantity.

## Contract
- Operations are stock, reserve, capture and release, in
  integer cents only, USD settlement only. Float, string,
  bool, zero, negative and over-cap amounts are rejected
  before any write, and so are float, string, bool, zero,
  negative and over-cap quantities. Stock is an administrator
  dry-run inventory top-up for one product id; reserve names
  the wallet, product, quantity and total amount; capture and
  release name the booking and take amount, product and
  quantity from the booking row, never from the caller.
- Reserve is one transaction: wallet row locked first, then
  the inventory row, then conditional wallet debit into a
  hold and conditional inventory move from available to
  reserved, one balanced hold journal (wallet:user negative,
  wallet:hold positive), the hold row in state booked (so the
  Story 156 wallet release path, which only releases state
  held, cannot bypass the booking and strand the inventory),
  the booking row in
  state reserved, the old-ledger mirror, the idempotency
  claim and one audit row. Insufficient funds or insufficient
  stock writes no booking, no hold, no journal and no
  movement; only the audit row records the refusal.
- Capture is one transaction from state reserved only:
  inventory reserved to sold, one balanced capture journal
  (wallet:hold negative, revenue positive), hold state
  captured, booking state captured, claim and audit.
  Available balance does not move at capture, because reserve
  already took it, so wallet balance still equals the sum of
  wallet:user journal legs and the old-ledger mirror.
- Release is one transaction from state reserved only:
  inventory reserved back to available, conditional wallet
  credit back, one balanced release journal (wallet:hold
  negative, wallet:user positive), hold state released,
  booking state released, old-ledger mirror, claim and audit.
  A release that would pass the balance cap is overflow and
  the booking stays reserved.
- Booking states are reserved, captured and released.
  Captured and released are terminal: double capture, double
  release, capture after release and release after capture
  under a new key are invalid and write no movement. Failed
  is an audit and result state only, never a booking row, so
  a refused reserve can be retried after a top-up or restock.
- Idempotency key is unique in the claim table, the booking
  table and the journal table. The wallet row lock (inventory
  row lock for stock) serialises racing operations, then an
  existing claim is checked, so a replay returns duplicate
  with the first booking and journal ids and moves nothing.
  Replay with a different operation, wallet, product,
  quantity, amount or booking fails as mismatch. A cross-
  wallet race on one key loses on a unique key and rolls its
  balance and inventory changes back.
- No oversell and no negative wallet: reserve requires
  available balance at least the amount and available
  quantity at least the quantity, checked under the row locks
  and again in the conditional UPDATE guards. Capture and
  release require reserved quantity at least the booking
  quantity in their conditional UPDATE guard, so a corrupt
  inventory row fails closed and rolls back.
- Role and capability checks sit at the service boundary.
  Stock needs an administrator actor with manage_options.
  Reserve, capture and release need the wallet owner with a
  customer, reseller, affiliate or subscriber role, or an
  administrator, and the booking owner must equal the named
  wallet. Anonymous and other-user actors are forbidden. The
  WordPress entry point derives the actor from the current
  user and capability, never from request data. No public
  trigger: no REST route, no AJAX, no form. The service
  refuses any host except test2.
- Audit trail is append-only: one row per terminal outcome
  (applied, duplicate, mismatch, insufficient, oversell,
  overflow, forbidden, invalid, failed) with actor, wallet,
  booking, product, quantity, amount, journal, hold and the
  idempotency key. No secret, supplier or catalogue fact is
  stored. Migration is versioned and idempotent on repeat
  load; downgrade proof drops shadow tables from the same
  DDL, deploy rollback is a revert and old code ignores the
  new tables.
- Limits, stated plainly: amount and product are supplied by
  internal code only, so the checkout story must derive the
  amount from the published product price before any customer
  can reach this; stock is a dry-run inventory record, not a
  WooCommerce stock sync and not a supplier order; capture
  confirms a dry-run booking only, it provisions nothing and
  pays nobody; a captured booking cannot be refunded yet,
  because wallet refund only references a debit journal;
  holds still have no expiry, so a reserved booking holds
  money and stock until capture or release; one product and
  one quantity per booking, no cart, tax, coupon or discount.

## Evidence
- Unit: tests/test_story157_order_booking.py in tests/run.py,
  including executed PHP fixtures for float, string, bool,
  zero, negative and overflow amounts and quantities, the
  authorisation matrix, balanced legs per operation, state
  transitions, payload hash sensitivity and quantity guards.
- Test2 proof marker data-order-booking-proof asserted by
  staging smoke: wallet credit, stock, duplicate and mismatch
  stock replay, reserve, duplicate and mismatch reserve
  replay, oversell and insufficient refusals with no partial
  booking, capture, duplicate capture, double capture and
  release-after-capture refusals, second reserve and release,
  duplicate release, double release and capture-after-release
  refusals, three forbidden actors, invalid and overflow
  fixtures, inventory row lock race, audit applied count,
  migration repeat, downgrade shadow drop, final balance,
  held, old-ledger and journal sums agreeing, and final
  inventory available, reserved and sold quantities.
- Independent reviewer and security verdicts on the exact head
  (money and SQL, high risk), green checks, policy-approved
  label by coordinator only after those pass. Money story:
  never auto-approved, Sohail decides merge and deploy.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 157.
Story ask: does Story 157 add a replay-safe, race-safe dry-run
booking service (stock, reserve, capture, release) on test2 at
exact head, without oversell, a negative wallet, a partial
booking or a double capture or release?
- ASK: each gate names question, who, Story 157, head.
- CHECK: CI, reviewer, security, smoke proof exact head, stale
  or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, proof marker values, no secrets.
- PICK: owner merges and deploys test2 only on Sohail decision,
  else repair, next, park or discard.
