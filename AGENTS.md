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
Unknown never PASS. Auto-approve OFF. Dry-run ON: no provisioning/payment.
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
Unknown recorded unknown, never invented.

Services CLI-first: DirectAdmin, Cloudflare, GitHub, WordPress.

## Clean-code gates (Story 23, DEF-008)
Contract completeness before build: visual, data, security, unknown,
stale, behavioural dimensions explicit or N/A because <reason>
(scripts/factory/contract_completeness.py, story 23+). Behavioural +
property tests, red first; string-presence alone is not proof.
Screenshot evidence = 4-view sha256 manifest (screenshot_gate.py).
Defect registry policy/defects.json: every defect clause->test->marker
same cycle, unique DEF id, policy_gate.py in CI. First-pass measured
every CI run (first_pass.py); unknown never counted. Ratchet floor
--min-rate 0.35 (measured 37.5% 2026-12-21, 6 yes/10 no/5 unknown);
floor only ever raised, never lowered to pass. No merge on reviewer FAIL.
