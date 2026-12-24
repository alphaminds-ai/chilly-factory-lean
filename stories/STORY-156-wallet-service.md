# Story 156: wallet service

Backend audit 2026-12-24 risk order, after Story 155 double-entry
journal. Sohail approved processing 2026-12-24 09:36 Asia/Dubai:
test2 only, dry-run ON, live parked. No real payment, provisioning,
payout, refund to a payment rail, or supplier order. No supplier
cost or key is read or shown. This story adds the smallest safe
wallet service on top of the Story 155 journal; order booking,
hold capture and hold expiry are later stories.

Current truth: chilly_wallets holds one balance_cents per user,
the old single-entry chilly_ledger mirrors it for dashboard and
admin reconciliation, store simulation debits conditionally, and
Story 155 journals are append-only with a unique idempotency key.
Nothing yet credits, holds, releases or refunds through one
checked service boundary.

## Contract
- Operations are credit, debit, hold, release and refund, in
  integer cents only, USD settlement only. Float, string, bool,
  zero, negative and over-cap amounts are rejected before any
  write; a balance that would pass the cap is overflow and
  writes nothing. Available balance is chilly_wallets
  balance_cents; held money sits in the wallet:hold journal
  account and a holds row, so a hold lowers what can be spent.
- Every applied operation writes, in one transaction, the
  conditional wallet balance update, one balanced double-entry
  journal with two legs, the hold row change where relevant, one
  old-ledger mirror row so dashboard and admin reconciliation
  keep agreeing, and one audit row. The journal is never summed
  with the old ledger anywhere, so nothing double counts. Any
  failed step rolls the whole operation back.
- Idempotency key is unique in the journal table. The wallet row
  is locked FOR UPDATE first, then an existing journal for the
  key is checked, so racing debits and holds on one wallet
  serialise and a replay returns duplicate with the first
  journal and hold ids, never a second movement. Replay with a
  different operation, wallet, amount, currency, hold or refund
  reference fails as mismatch and writes no movement. A
  cross-wallet race on one key loses on the unique journal key
  and rolls its balance change back.
- No negative prepaid wallet: debit and hold require available
  balance at least the amount, checked under the row lock and
  again in the conditional UPDATE guard. Insufficient writes no
  movement. Release is whole-hold only, amount must equal the
  held amount, state moves held to released once; a second
  release under a new key is invalid, under the same key it is
  duplicate. Refund is admin only, must reference a posted debit
  journal for the same wallet, and cumulative applied refunds
  against that debit never pass the debit amount.
- Role and capability checks sit at the service boundary.
  Credit and refund need an administrator actor with
  manage_options. Debit, hold and release need the wallet owner
  with a customer, reseller, affiliate or subscriber role, or an
  administrator. Anonymous and other-user actors are forbidden.
  The WordPress entry point derives the actor from the current
  user and capability, never from request data. No public
  trigger: no REST route, no AJAX, no form. The service refuses
  any host except test2.
- Audit trail is append-only: one row per terminal outcome
  (applied, duplicate, mismatch, insufficient, overflow,
  forbidden, invalid, failed) with actor, wallet, operation,
  amount, currency, journal, hold and refund reference ids and
  the idempotency key. No secret, supplier or catalogue fact is
  stored. Migration is versioned and idempotent on repeat load;
  downgrade proof drops shadow tables from the same DDL, deploy
  rollback is a revert and old code ignores the new tables.
- Limits, stated plainly: credit is an admin dry-run top-up
  record, not a payment; refund returns wallet credit only, not
  money to a card or bank; holds have no expiry and no capture
  yet, release then debit is the only path; one USD wallet per
  user, no organisation wallet yet; Story 155 correction
  journals must not reverse a wallet journal until a
  wallet-aware reversal story updates balance, hold and audit
  with it.

## Evidence
- Unit: tests/test_story156_wallet_service.py in tests/run.py,
  including executed PHP fixtures for float, string, bool, zero,
  negative and overflow amounts, the authorisation matrix,
  balanced legs per operation, payload hash sensitivity and
  balance guards.
- Test2 proof marker data-wallet-service-proof asserted by
  staging smoke: credit, debit, hold, insufficient while held,
  release, refund against the debit, final debit to zero,
  duplicate and mismatch replay, three forbidden actors, five
  invalid fixtures (float, string, bool, double release,
  over-refund), two overflow fixtures, wallet row lock race,
  audit applied count, migration repeat, downgrade shadow drop,
  final available, held, old-ledger and journal sums all zero.
- Independent reviewer and security verdicts on the exact head
  (money and SQL, high risk), green checks, policy-approved
  label by coordinator only after those pass. Money story:
  never auto-approved, Sohail decides merge and deploy.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 156.
Story ask: does Story 156 add a replay-safe, race-safe wallet
service (credit, debit, hold, release, refund) on test2 at exact
head, dry-run only, without a negative balance or double count?
- ASK: each gate names question, who, Story 156, head.
- CHECK: CI, reviewer, security, smoke proof exact head, stale
  or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, proof marker values, no secrets.
- PICK: owner merges and deploys test2 only on Sohail decision,
  else repair, next, park or discard.
