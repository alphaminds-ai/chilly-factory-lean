# Story 12 Supplier catalogue staging import (dry-run)
Risk: high (hooks, post/meta writes). Dry-run, test2 only, no supplier
credentials, no live catalogue, no provisioning/payment.
## Contract
- WHEN supplier rows arrive, each row SHALL validate by type: non-empty
  sku/destination, positive data_mb/validity_days/price_cents, 3-letter
  currency; invalid or duplicate-sku rows SHALL be rejected, never imported.
- WHEN import runs on test2, valid rows SHALL become DRAFT products only
  (never published), idempotent by supplier sku meta: re-run creates 0 new.
- Import SHALL be labelled staging test supplier; no invented carrier,
  coverage, speed or price claims beyond the row itself.
- Smoke SHALL assert import marker: imported>=1, drafts only, dry-run=1.
## Forbidden
Publishing imported products, real supplier API calls/credentials,
provisioning, payment, live changes.
## Metrics
metrics.csv story-12 row; lead measured, tokens unknown unless metered.
