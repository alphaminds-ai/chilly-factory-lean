# Story 25 — Dashboard approval queue view
Approval: Sohail approved Batch A stories 24-27 as a named batch 2026-12-21 and directed proceed with pending ready stories.
Risk: standard (read-only display in existing admin-only dashboard; no new hooks/options/auth/money surface). Test2 only, dry-run ON, live parked, auto-approve OFF. Depends on Story 24 (in review, PR #59); built on main without touching PR #59.
## Contract
- Ensures: admin-only approval queue in the existing factory dashboard (manage_options; locked view shows no queue data), as its own toggle view beside synchronous/asynchronous/remediation.
- Ensures: awaiting-approval list derived only from real records: story files in stories/ (approval record and risk parsed from file text), open GitHub issues/pull requests from the snapshot source, metrics.csv rows. Every item traces to its file and/or issue/PR number and head.
- Ensures: states distinct and derived, never invented: awaiting-approval (no Sohail approval record and no metrics row, or open high-risk PR whose policy approval is not proven), approved (approval record, no open matched issue/PR, no metrics row), active (open matched issue/PR), blocked (matched open record labelled/titled blocked), done (metrics row recorded, no open matched record; deploy/smoke proof not claimed by this snapshot and labelled as such), unknown (source missing).
- Ensures: approval parsing strict: only an approval line naming Sohail counts; "policy-approved label required", an approved design, or evidence text never counts as Sohail approval. Recorded done outranks a missing in-file approval record, so merged stories never reappear as awaiting approval.
- Ensures: high-risk open PRs flagged "needs Sohail policy approval, exact head <sha>" unless a policy-approved label is in the snapshot record; a present label still notes exact-head binding unknown from the label alone. Unparseable risk is unknown and flagged the same way, never assumed standard.
- Ensures: missing story/issue/PR source renders queue unknown, never empty, never PASS; stale snapshot labels the queue STALE with the rest of the dashboard.
- Forbidden: approving from the dashboard (no approve control, form or action; approval happens outside the dashboard), invented state/counts, hardcoded story lists, secrets, live changes, auto-approve, self-approval.
## Evidence
Red tests first, local tests + PHPStan, PR CI, independent reviewer exact head, staging smoke (anonymous leak check covers queue marker), Sohail phone check. Builder does not self-verdict or apply the policy-approved label.
