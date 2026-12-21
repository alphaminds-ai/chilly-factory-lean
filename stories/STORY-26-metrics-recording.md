# Story 26 metrics truth recording/reporting only
Approval: Sohail 2026-12-21 split: recording/reporting merge,
blocking enforcement parked. Batch A approved.
Risk: high (gates). Policy: green auto-approve (below).
## Contract
- Ensures: per story lead/tokens/human minutes recorded where
  measured, else literal unknown; lead only from start/end
  timestamps, never estimated. Duplicate story row refused at
  recording time; invalid first-pass/negative values refused.
- Ensures: report computes first-pass yes/no/unknown and rate only
  from bound rows (metrics slug matches a stories/STORY-*.md file);
  unbound/invented rows listed, never counted; duplicate bound rows
  counted once, conflicting verdicts become unknown.
- Ensures: lead/tokens/human totals sum measured values only, with
  measured/unknown counts beside them; no measured value means
  total unknown, never zero. Unknown never counts as pass.
- Ensures: dashboard async panel shows the metrics summary from
  metrics.csv via dashboard_snapshot; missing source is unknown.
- Forbidden: blocking enforcement (parked: no CI failure, merge
  block, deletion/rename guard), invented numbers, counting
  unknown as pass, secrets, live, Version 1 changes.
- Green auto-approve: green CI + reviewer PASS + security PASS on
  exact head = policy label/merge/deploy without asking Sohail;
  red/failed = repair or dead-letter, never merge. Exception:
  money, live, secrets or big decisions are never auto-approved;
  they come to Sohail.
## Evidence
Red tests incl. gaming traps, local CI, PR CI, reviewer + security
exact head, merge, deploy smoke. Report-only: exit 0 on bad data.
