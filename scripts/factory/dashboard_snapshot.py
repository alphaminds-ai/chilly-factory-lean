#!/usr/bin/env python3
"""Build factory dashboard snapshot from real sources only.

Sources: stories/*.md, metrics.csv, policy/defects.json, and GitHub
issues/PRs/runs via the organisation CLI helper (CLI first, no MCP).
Unknown stays unknown; a failed source is labelled, never invented.
Writes wp-content/plugins/example-hello-v2/data/factory-status.json.
"""
from __future__ import annotations
import csv, json, subprocess, sys
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HELPER = Path.home() / "workspace/custom-connectors/custom.github-org-actions/bin/github_org_actions.py"
sys.path.insert(0, str(Path(__file__).parent))
import remediation

STAGES = [
    ("contract", "1 Contract", "Story is contract: clauses, forbidden, evidence per clause. Sohail approves story or named batch."),
    ("build", "2 Build + local verify", "Red test first, local CI identical to CI. Red local = no pull request."),
    ("ci", "3 Deterministic CI + anti-gaming", "Contract, sabotage, secret scan, PHPStan, unit. Catastrophic guards unconditional."),
    ("review", "4 Bounded review", "Standard one reviewer; high risk security verdict + policy approval, exact head."),
    ("staging", "5 Serialized staging", "Single deploy lock, test2 only, smoke asserts state, rollback redeploys previous code."),
]

def gh(*args):
    try:
        out = subprocess.run([sys.executable, str(HELPER), "--repo", "chilly-factory-lean", *args],
                             capture_output=True, text=True, timeout=120)
        return json.loads(out.stdout) if out.returncode == 0 else None
    except Exception:
        return None

def main():
    stories = sorted(p.name for p in (ROOT / "stories").glob("STORY-*.md"))
    metrics = list(csv.DictReader((ROOT / "metrics.csv").open())) if (ROOT / "metrics.csv").exists() else []
    defects = json.loads((ROOT / "policy/defects.json").read_text()).get("defects", []) \
        if (ROOT / "policy/defects.json").exists() else []
    prs, issues, runs = gh("pr-list"), gh("issue-list"), gh("runs", "--per-page", "20")
    runs = runs or []
    failed = [r for r in runs if r.get("conclusion") in ("failure", "cancelled")]
    deploy = next((r for r in runs if "Staging" in r.get("name", "")), None)
    ci = next((r for r in runs if r.get("name") == "CI"), None)
    async_runs = [r for r in runs if "Async" in r.get("name", "") or "QA" in r.get("name", "")]
    def run_text(r):
        return f"{r['name']} #{r['id']} {r.get('conclusion') or r.get('status')} ({r.get('branch')})" if r else "unknown"
    activities = {
        "contract": [f"{len(stories)} story contracts in repo", *[f"Open issue #{i['number']}: {i['title']}" for i in (issues or [])]],
        "build": [f"Open PR #{p['number']}: {p['title']} @ {p['sha']}" for p in (prs or [])] or ["No open pull request"],
        "ci": [run_text(ci)],
        "review": ["Verdicts bound to exact head; fresh verdict on new head",
                   *[f"PR #{p['number']} awaiting verdict at {p['sha']}" for p in (prs or [])]],
        "staging": [run_text(deploy), "test2.blackbyte.net only; live parked; dry-run on"],
    }
    blockers = {
        "contract": [] if issues is not None else ["GitHub issues source unknown"],
        "build": [] if prs is not None else ["GitHub PR source unknown"],
        "ci": [run_text(r) for r in failed if r.get("name") == "CI"][:3],
        "review": ["Sohail policy approval required before high-risk merge"],
        "staging": [run_text(r) for r in failed if "Staging" in r.get("name", "") or "QA" in r.get("name", "")][:3],
    }
    dead = []
    for r in failed:
        case = {"error": f"{r['name']} {r.get('conclusion')} attempts unknown"}
        verdict = remediation.remediate(case)
        dead.append({"item": run_text(r), "url": r.get("url", ""),
                     "classification": verdict["classification"],
                     "action": verdict["action"], "reason": verdict["reason"],
                     "auto_merge": False})
    snap = {
        "generated_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
        "source": "stories + metrics.csv + policy/defects.json + GitHub CLI helper",
        "stages": [{"id": i, "name": n, "rule": rule, "activities": activities[i],
                    "blockers": blockers[i]} for i, n, rule in STAGES],
        "async": {"activities": [run_text(r) for r in async_runs] or ["unknown: no async run in latest 20 or source unavailable"],
                  "blocker_queue": [f"Issue #{i['number']}: {i['title']}" for i in (issues or [])],
                  "metrics_rows": len(metrics),
                  "metrics_unknown": sum(1 for m in metrics if m.get("tokens") == "unknown"),
                  "defects": defects},
        "remediation": {"dead_letter": dead,
                        "rules": "classify, one bounded fix, local re-check, re-enter with fresh verdicts or escalate; never auto-merge"},
        "guardrails": {"auto_approve": "OFF", "dry_run": "ON", "version1": "paused",
                       "live": "parked", "staging": "test2.blackbyte.net"},
    }
    out = ROOT / "wp-content/plugins/example-hello-v2/data/factory-status.json"
    out.write_text(json.dumps(snap, indent=1))
    print(f"snapshot {snap['generated_at']} stages=5 dead_letter={len(dead)} -> {out}")

if __name__ == "__main__":
    main()
