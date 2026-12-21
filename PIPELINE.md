# Pipeline
Sync: contract | build+local_ci | CI gates | bounded review | staging lock+smoke+rollback
Async: blocker queue -> remediation (1 bounded fix) -> re-enter sync / escalate
Gates kept (proven): check_contract, sabotage_suite, PHPStan L6, gitleaks,
staging_smoke version/state assertion, downgrade-on-load rollback.
Deleted legacy: dispatcher, watchdog, risk_score, dashboard, bootstrap
mirror, duplicate verdict lanes, spec/doc archive (in archive tag).
Green auto-approve: green CI + reviewer + security PASS exact head
= policy label/merge/deploy, no asking; red = repair/dead-letter.
Exception: money, live, secrets or big decisions are never
auto-approved; they come to Sohail.
Metrics: Story 26 recording/reporting only, blocking parked.
Every gate: Ask Check Decide Save Pick, policy/gates.json (record-keeping, not proof; dashboard gate status unknown/stale only, never PASS from a repo file). ASK question/who/exact head+story; CHECK evidence, unknown unknown, stale does not count; DECIDE PASS/FAIL-repair/PARK-decision/DISCARD-rewrite; SAVE record where with ids, no secrets; PICK next action, named lane, no idle blocked work.
