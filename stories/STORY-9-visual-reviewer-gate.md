# Story 9 Independent visual reviewer gate
Risk: high (CI gate, workflows). Dry-run, test2 only.
## Contract (Rattle requires/ensures/invariants/forbidden)
- WHEN a PR changes theme/design/smoke, visual baseline SHALL be the
  versioned design/visual-baseline.json approved by Sohail 2026-12-20;
  builder SHALL NOT change baseline without policy-approved label.
  Evidence: CI baseline guard + test_story9.
- WHEN staging smoke runs mobile/desktop light/dark, computed styles
  SHALL be emitted as JSON and compared by scripts/factory/visual_gate.py
  against baseline; any mismatch/unknown SHALL fail smoke.
  Evidence: visual_gate unit tests + staging smoke artifact.
- WHEN verdicts are posted, visual verdict SHALL come from a lane
  separate from builder (independent reviewer), bound to exact head;
  builder-posted visual PASS SHALL NOT count. Evidence: verdict comment
  naming reviewer lane + head.
## Forbidden
Weakening baseline/tolerance to pass, builder self-certifying visuals,
invented claims, live changes.
## Metrics
metrics.csv row story-9, unknown stays unknown.
