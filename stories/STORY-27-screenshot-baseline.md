# Story 27 screenshot baseline recording/reporting only
Approval: Sohail 2026-12-21 split: recording/reporting merge,
blocking enforcement parked. Batch A approved.
Risk: high (gates). Policy: green auto-approve (below).
## Contract
- Ensures: mobile/desktop light/dark screenshots recorded in a
  manifest with sha256, byte size and real PNG dimensions; PNG is
  decoded (signature, chunk CRCs, IHDR, IDAT inflate + scanline
  length), fake/truncated/corrupt PNG records unknown, never a hash.
- Ensures: diff report per view is same, changed or unknown, with
  baseline/current hash and dimensions and dimension-change flag;
  identical hash across views is flagged as duplicate, not four
  distinct views. Missing baseline/current, invalid manifest, or
  manifest hash/dimension mismatch with the file is unknown.
  Unknown never counts as same or pass.
- Ensures: builder cannot change the baseline silently:
  design/screenshot-baseline.json starts all-unknown (no approved
  screenshot recorded yet, nothing invented) and the existing CI
  goalpost guard requires the policy-approved label to change it,
  exactly as design/visual-baseline.json. The report also flags a
  baseline change without that label.
- Forbidden: blocking enforcement (parked: screenshot diff, missing
  or unknown screenshot never fails CI or blocks merge; report CLI
  always exits 0), fake PNG, same image four views presented as
  distinct, invented baseline hashes, secrets, live, Version 1.
- Green auto-approve: green CI + reviewer PASS + security PASS on
  exact head = policy label/merge/deploy without asking Sohail;
  red/failed = repair or dead-letter, never merge. Exception:
  money, live, secrets or big decisions are never auto-approved;
  they come to Sohail.
## Evidence
Red tests incl. gaming traps, local CI, PR CI, reviewer + security
exact head, merge, deploy smoke. Report-only: exit 0 on bad data.
