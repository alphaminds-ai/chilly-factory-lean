# Pipeline
Sync: contract | build+local_ci | CI gates | bounded review | staging lock+smoke+rollback
Async: blocker queue -> remediation (1 bounded fix) -> re-enter sync / escalate
Gates kept (proven): check_contract, sabotage_suite, PHPStan L6, gitleaks,
staging_smoke version/state assertion, downgrade-on-load rollback.
Deleted legacy: dispatcher, watchdog, risk_score, dashboard, bootstrap
mirror, duplicate verdict lanes, spec/doc archive (in archive tag).
