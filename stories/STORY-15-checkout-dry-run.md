# Story 15 Checkout dry-run
Risk: high (money, SQL). Dry-run ON: no payment, no provisioning.
## Contract
- WHEN checkout dry-run executes for test user, it SHALL create exactly
  one order per idempotency key (replay returns original, no double debit).
- Debit SHALL be one conditional UPDATE (balance>=amount, affected-rows
  checked); insufficient SHALL reject with balance/ledger unchanged.
- Ledger SHALL append exactly one debit entry per successful checkout and
  reconcile to wallet balance.
- State SHALL be enum-typed (quoted/reserved/dry_run_complete/rejected);
  no payment gateway, supplier or provisioning call exists in the path.
- Smoke SHALL assert checkout marker: orders=1, replay=original,
  balance and ledger reconciled, dry-run=1.
## Forbidden
Real payment/provisioning, publishing, live changes, secrets in code.
## Metrics
metrics.csv story-15 row.
