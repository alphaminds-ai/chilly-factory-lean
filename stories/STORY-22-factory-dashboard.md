# Story 22 staging factory dashboard
Approved: Sohail 2026-12-21 asked for staging dashboard. Test2 only.
Risk standard: read-only display, admin-only, no options/hooks beyond
shortcode + enqueue, no money/auth/supplier surface.
## Contract
- Ensures: five synchronous stages shown in order (contract, build +
  local verify, deterministic CI + anti-gaming, bounded review,
  serialized staging), each with current activities and blockers.
- Ensures: toggle switches synchronous / asynchronous / remediation
  (dead-letter) views; every toggle control works, aria-pressed synced.
- Ensures: asynchronous view shows blocker queue, nightly/async work,
  metrics with unknown recorded unknown, never invented.
- Ensures: remediation view shows dead-letter items classified by
  remediation.py rules (critical/rate-limited/transient/validation),
  bounded action, escalate/requeue/re-enter, auto-merge always off.
- Ensures: every panel traces to a source record (GitHub issue/PR/run,
  story file, metrics.csv, policy/defects.json) with snapshot time
  shown; stale or missing source labelled unknown, never PASS.
- Ensures: dashboard admin-only (manage_options); anonymous and
  customer/reseller/affiliate see locked notice, no pipeline data.
- Ensures: mobile/desktop, light/dark, no horizontal overflow.
- Forbidden: hardcoded counts/status, secrets, live, Version 1,
  auto-approve, dispatcher/swarm polling, dashboard as coordinator.
## Evidence
Red test, local CI, PR CI, independent reviewer exact head, merge,
deploy smoke, QA mobile/desktop light/dark, Sohail phone check.
