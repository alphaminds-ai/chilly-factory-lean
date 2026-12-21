# Story 23 clean-code gates
Approved: Sohail 2026-12-21 "Proceed" on solutions list (contract
completeness, behavioural/property, screenshot baseline, defect
registry, first-pass target). One story, one lane, isolated tree.
Risk: high (scripts/factory gates + CI workflow; policy-approved).
## Contract
- visual: N/A because backend gate code only, no rendered surface changes; screenshot manifest gate guards future UI stories.
- data: gates read only repo records (story contracts, policy/defects.json, metrics.csv, screenshot manifest), nothing hardcoded, counts derived.
- security: fail-closed parsers, no secrets, no network, no options/hooks; gate weakening needs policy-approved, reviewer FAIL blocks merge.
- unknown: missing dimension, missing view, unknown first-pass rows never PASS; unknown reported as unknown, never invented or counted.
- stale: contract must state stale handling; screenshot hash mismatch and superseded snapshot labelled, never silently accepted as current.
- behavioural: red test first; behavioural and property tests (mutation deletion, rate bounds), string-presence-only tests do not count as proof.
- Forbidden: auto-approve, live deploy, weakening any existing gate, counting unknown as pass, merging on reviewer FAIL, bundled stories.
## Evidence
- first-pass: recorded in metrics.csv after merge/smoke, unknown stays unknown, rework and gate catches counted honestly.
Red tests, local CI, PR CI, independent reviewer + security exact head,
merge, staging deploy smoke, first-pass report printed in CI.
