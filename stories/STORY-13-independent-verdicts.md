# Story 13 Independent reviewer + security verdicts
Risk: high (gate). 
## Contract
- WHEN a PR is high-risk, merge SHALL require reviewer PASS and security
  PASS bound to exact head, from lanes distinct from builder and each other.
- WHEN any verdict is FAIL, stale-head, missing, or same-lane as builder,
  verdict gate SHALL fail closed (unknown never PASS).
- Verdict gate SHALL be machine-checked (scripts/factory/verdict_gate.py)
  with unit tests for pass/fail/stale/same-lane/missing.
## Forbidden
Builder self-verdict counting as independent, auto-approve.
## Metrics
metrics.csv story-13 row.
