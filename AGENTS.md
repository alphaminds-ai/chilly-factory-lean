# Factory V2 — Gemini lean only

Clean rebuild 2026-12-20. Legacy archive tag: `archive/pre-gemini-rebuild-2026-12-20`.
No coordinator centre. No dispatcher spawning. No duplicate verdict lanes.
No numeric risk scorer. No dashboard. No bootstrap mirror.

## Five synchronous stages (block merge/Done)
1. Contract — story is contract: EARS clauses, declared areas, forbidden,
   failure behaviour, evidence per clause. Material ambiguity blocks ready.
2. Build + local verify — FIFO, concurrency 1-2, red test first,
   `scripts/local_ci.sh` identical local/CI. Red local = no PR.
3. Deterministic CI + anti-gaming — contract, sabotage, secret scan,
   PHPStan, unit. Catastrophic guards unconditional, non-overridable.
4. Bounded review — binary routing: standard = one reviewer, 1 pass +
   1 revision, then human. High (workflows, gates, money, auth, SQL,
   hooks, REST/AJAX, options/meta) = security verdict + policy-approved.
   Approval bound to exact head; new head = fresh verdict.
5. Serialized staging — single deploy lock (concurrency cancel=false),
   ONLY test2.blackbyte.net, smoke asserts version/state, stateful
   rollback = redeploy previous code, downgrade-on-load reverses state.

Done = merged plus deployed plus smoke. skipped deploy is not Done.
Unknown never PASS. Green auto-approve ON (Sohail 2026-12-21):
green CI + reviewer PASS + security PASS on exact head = policy
label/merge/deploy without asking; red/failed = repair/dead-letter.
Exception: money, live, secrets or big decisions are never
auto-approved; they come to Sohail.
Dry-run ON: no provisioning/payment.
Version 1 paused/untouched. Live parked.

## Asynchronous (never blocks ordinary story)
Blockers -> async queue -> remediation agent (bounded: classify, one fix,
local re-check, re-enter sync pipeline fresh verdict, or escalate human).
Never auto-merge remediation. Nightly: mutation/deep scans/defect hunt.
Metrics aggregation. Slow/noisy/statistical work lives here only.

## Tool discipline
ALL tool calls CLI first. GitHub CLI only (no GitHub MCP). MCP requires Sohail or coordinator recorded approval. If no CLI exists, build a CLI wrapper. Browser is last
(login/visual/human only). Secrets never in chat/code/logs; names only.

## Rust principles in PHP
Strict types, value objects (MoneyCents), enums for state, exhaustive
match, Result-style returns over exceptions for domain failures,
invalid states unrepresentable, ownership = single writer per aggregate,
borrow = read-only views, no null where a type can say it.

## Metrics from story 1
metrics.csv per story: lead ready->smoke, active vs wait, tokens,
human minutes, first-pass, rework rounds, gate catches, escapes.
Unknown recorded unknown, never invented. Story 26: recording/
reporting only (scripts/factory/metrics_report.py, dashboard async
panel); blocking enforcement parked, report never blocks merge.

Services CLI-first: DirectAdmin, Cloudflare, GitHub, WordPress.

## Ask Check Decide Save Pick at every gate
Policy: `policy/gates.json` (validator `scripts/factory/gates.py`). ASK = what question must this gate answer, who/what is asked, exact head/story named. CHECK = evidence checked; unknown stays unknown, stale head does not count. DECIDE = PASS / FAIL-repair / PARK-decision / DISCARD-rewrite. SAVE = record saved where, with ids/links, no secret values. PICK = next action picked, named owner/lane, no idle blocked work.
Green CI + reviewer PASS + security PASS exact head = auto-approve label/merge/deploy; red/FAIL = repair/dead-letter; money, live, secrets or big decision = park for Sohail; cannot fix = discard and rewrite. Trust boundary: policy/gates.json, the contract checker and the dashboard snapshot are record-keeping, not proof; dashboard gate status is unknown/stale only and never renders PASS from a repo file. Proof is green CI plus reviewer and security verdicts on the exact head, checked on GitHub. New/changed story contracts carry `## Ask Check Decide Save Pick`, a `Story ask:` line and `- ASK:`/`- CHECK:`/`- DECIDE:`/`- SAVE:`/`- PICK:` lines referencing policy/gates.json; CI checks changed contracts only.
