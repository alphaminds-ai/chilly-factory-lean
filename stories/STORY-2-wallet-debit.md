# Wallet atomic debit dry-run
Risk: high. Dry-run only. No provisioning/payment/live.
## Contract (EARS)
- WHEN story starts, system SHALL have red test first. Evidence: test commit.
- WHEN built, system SHALL pass local_ci identical CI. Evidence: CI run.
- IF invalid state attempted, system SHALL reject by type/validation, never coerce silently.
- WHEN merged, system SHALL deploy test2 serialized and smoke pass. Evidence: deploy run.
## Rust principles
Value objects, enum state, exhaustive match, Result returns, single writer.
## Forbidden
Secrets in code, weakening tests/gates, wp-admin for customers/resellers,
supplier access beyond Sohail+Muse, live changes.
## Metrics
Record lead/active/wait/tokens/human/first-pass/rework in metrics.csv.
- WHEN debit exceeds balance, system SHALL reject atomically (conditional UPDATE/row lock), balance unchanged.
- WHEN two debits race, system SHALL allow at most balance total.
