# Story 140: CI guardrail for supplier secrecy and money safety

Sohail approved order 2026-12-23: CI workflow setup first as one
small story, then US-09 header follow-up. Test2 only, live parked,
dry-run ON, Version 1 paused. Story 125 stays in async repair and
does not block this line.

Contract:
- Risk-tiered PR and deploy gate in
  scripts/factory/money_secrecy_gate.py, wired into ci.yml and
  staging-deploy.yml. Actions stay pinned by full commit SHA.
- The gate MUST fail when raw supplier cost, a supplier key, an
  activation secret, or personal data reaches a public response, a
  language-model tool, a log, or a partner/customer screen.
- Detection MUST track taint through assignments and multi-line
  sink statements; simple text search alone is not enough. Prose
  warnings and boolean key-presence checks MUST NOT false-fail.
- Repair 9 (2026-12-24): detection is a balanced PHP/JS parser and
  AST taint evaluation, not regex operand stripping. Doubly
  parenthesised comparison operands containing calls and
  non-sensitive double-quoted literals in comparisons MUST pass;
  bareword array interpolation ($plan[wholesale_cost]) and an
  assignment hidden inside a comparison operand whose target is
  later sunk, same-file or cross-file, MUST fail.
- Schema, payout, refund, supplier adapter, wallet, ledger,
  checkout, and provisioning changes are high risk and MUST NOT
  auto-merge without the policy-approved label, which is applied
  only after green checks plus independent reviewer and security
  PASS on the exact head.
- Bad fixtures in tests/test_story140_money_secrecy_gate.py MUST
  prove each sink class fails; good fixtures MUST pass.
- Unknown is never PASS: unreadable diff or file fails closed.
- Forbidden: live deploy, real payment, provisioning, payout,
  refund, secret values in code, logs, or evidence.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 140.
Story ask: does Story 140 block supplier-secrecy and money-safety
leaks in CI and deploy on test2, at exact head?
- ASK: each gate names question, who, Story 140, head.
- CHECK: CI, bad-fixture tests, reviewer, security, deploy smoke.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, no secret values.
- PICK: merge and deploy, repair, US-09 header next, park, owner.
