# Story 10 Database concurrency proof on test2
Risk: high (SQL, money). Dry-run only, test data only, test2 only.
## Contract (Rattle requires/ensures/invariants/forbidden)
- WHEN plugin loads schema 3, tables wp_chilly_wallets,
  wp_chilly_orders (UNIQUE idempotency_key), wp_chilly_ledger
  SHALL exist via dbDelta; downgrade code SHALL run safely.
  Evidence: smoke data-db-proof attributes.
- WHEN 20 parallel-connection debits of 1000 race a 10000 balance,
  exactly 10 SHALL succeed, balance SHALL end 0, never negative.
  Conditional UPDATE balance_cents>=amount, affected-rows decides.
- WHEN same idempotency key inserts race on parallel connections,
  exactly 1 order row SHALL exist; replay returns original.
- Ledger SHALL be append-only; sum(entries) SHALL reconcile wallet.
- Proof SHALL run once per schema on test user 999001 only, no public
  trigger, no real money/user/supplier/payment.
## Forbidden
Public proof endpoint, real money, weakening unique/conditional guards.
## Metrics
metrics.csv row story-10, unknown stays unknown.
