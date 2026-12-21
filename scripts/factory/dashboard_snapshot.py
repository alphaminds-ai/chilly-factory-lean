#!/usr/bin/env python3
"""Build factory dashboard snapshot from real sources only.

Sources: stories/*.md, metrics.csv, policy/defects.json, AGENTS.md
guardrails, and GitHub issues/PRs/runs via the organisation CLI helper
(CLI first, no MCP), or `gh api` when FACTORY_SNAPSHOT_GH=1 (staging
deploy workflow, GITHUB_TOKEN env, values never printed).
Unknown stays unknown: a failed/missing source is labelled unknown in
every panel it feeds, never rendered as empty/pass. Guardrails are
parsed from AGENTS.md, never hardcoded. Dead-letter classification
requires error evidence; run name/conclusion alone is unknown.
Writes wp-content/plugins/example-hello-v2/data/factory-status.json.
"""
from __future__ import annotations
import csv, json, os, re, subprocess, sys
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
UNKNOWN = "unknown"

def parse_guardrails(text):
    if not text:
        return {k: UNKNOWN for k in ("auto_approve", "dry_run", "version1", "live")}
    def find(pattern, value):
        return value if re.search(pattern, text, re.I) else UNKNOWN
    return {
        "auto_approve": find(r"auto-approve\s+off", "OFF") if re.search(r"auto-approve\s+off", text, re.I)
            else ("ON" if re.search(r"auto-approve\s+on", text, re.I) else UNKNOWN),
        "dry_run": "ON" if re.search(r"dry-run\s+on", text, re.I)
            else ("OFF" if re.search(r"dry-run\s+off", text, re.I) else UNKNOWN),
        "version1": find(r"version 1\s+paused", "paused"),
        "live": find(r"live\s+parked", "parked"),
    }

def run_text(r):
    return (f"{r['name']} #{r['id']} {r.get('conclusion') or r.get('status')}"
            f" ({r.get('branch')}) @ {r.get('sha', UNKNOWN)}") if r else UNKNOWN

def build_snapshot(*, now, stories, metrics, defects, prs, issues, runs,
                   guardrails_text, source_head):
    status = {k: ("ok" if v is not None else UNKNOWN) for k, v in
              dict(stories=stories, metrics=metrics, defects=defects, prs=prs,
                   issues=issues, runs=runs, guardrails=guardrails_text,
                   source_head=source_head).items()}
    failed = [r for r in runs if r.get("conclusion") in ("failure", "cancelled")] if runs else []
    deploy = next((r for r in runs if "Staging" in r.get("name", "")), None) if runs else None
    ci = next((r for r in runs if r.get("name") == "CI"), None) if runs else None
    async_runs = [r for r in runs if "Async" in r.get("name", "") or "QA" in r.get("name", "")] if runs else []
    def unk(src): return [f"unknown: {src} source unavailable"]
    activities = {
        "contract": ([f"{len(stories)} story contracts in repo"] if stories is not None else unk("stories"))
            + ([f"Open issue #{i['number']}: {i['title']}" for i in issues] if issues is not None else unk("GitHub issues")),
        "build": ([f"Open PR #{p['number']}: {p['title']} @ {p['sha']}" for p in prs]
                  or ["No open pull request (source ok)"]) if prs is not None else unk("GitHub PRs"),
        "ci": [run_text(ci)] if runs is not None else unk("GitHub runs"),
        "review": ["Verdicts bound to exact head; fresh verdict on new head"]
            + ([f"PR #{p['number']} awaiting verdict at {p['sha']}" for p in prs] if prs is not None else unk("GitHub PRs")),
        "staging": ([run_text(deploy)] if runs is not None else unk("GitHub runs")),
    }
    blockers = {
        "contract": [] if issues is not None else unk("GitHub issues"),
        "build": [] if prs is not None else unk("GitHub PRs"),
        "ci": [run_text(r) for r in failed if r.get("name") == "CI"][:3] if runs is not None else unk("GitHub runs"),
        "review": ["Sohail policy approval required before high-risk merge"]
            + ([] if prs is not None else unk("GitHub PRs")),
        "staging": [run_text(r) for r in failed
                    if "Staging" in r.get("name", "") or "QA" in r.get("name", "")][:3]
            if runs is not None else unk("GitHub runs"),
    }
    traces = {
        "contract": ["stories/STORY-*.md", "GitHub issues via CLI helper"],
        "build": ["GitHub pull requests via CLI helper"],
        "ci": [f"GitHub run {ci['id']} {ci.get('url','')}" if ci else "GitHub runs via CLI helper"],
        "review": ["GitHub pull requests via CLI helper", "PR verdict comments exact head"],
        "staging": [f"GitHub run {deploy['id']} {deploy.get('url','')}" if deploy else "GitHub runs via CLI helper"],
    }
    if runs is None:
        dead = None
    else:
        dead = []
        for r in failed:
            error = r.get("error") or ""
            if error:
                verdict = remediation.remediate({"error": error,
                                                 "attempts": r.get("attempts", UNKNOWN)})
                item = {"classification": verdict["classification"],
                        "attempts": verdict["attempts"], "action": verdict["action"],
                        "reason": verdict["reason"]}
            else:
                item = {"classification": UNKNOWN, "attempts": UNKNOWN,
                        "action": "escalate",
                        "reason": "insufficient-evidence: run name/conclusion only, attempts unknown"}
            dead.append({"item": run_text(r), "url": r.get("url", ""), **item,
                         "auto_merge": False,
                         "trace": f"GitHub run {r['id']} @ {r.get('sha', UNKNOWN)} {r.get('url','')}"})
    return {
        "generated_at": now.isoformat(timespec="seconds"),
        "source_head": source_head or UNKNOWN,
        "source": "stories + metrics.csv + policy/defects.json + AGENTS.md + GitHub CLI helper",
        "source_status": status,
        "stages": [{"id": i, "name": n, "rule": rule, "activities": activities[i],
                    "blockers": blockers[i], "trace": traces[i]} for i, n, rule in STAGES],
        "async": {
            "activities": [run_text(r) for r in async_runs] if runs is not None else unk("GitHub runs"),
            "blocker_queue": [f"Issue #{i['number']}: {i['title']}" for i in issues]
                if issues is not None else None,
            "metrics_rows": len(metrics) if metrics is not None else UNKNOWN,
            "metrics_unknown": sum(1 for m in metrics if m.get("tokens") == UNKNOWN)
                if metrics is not None else UNKNOWN,
            "defects": defects,
            "trace": ["metrics.csv", "policy/defects.json", "GitHub issues/runs via CLI helper"],
        },
        "remediation": {
            "dead_letter": dead,
            "rules": "classify, one bounded fix, local re-check, re-enter with fresh verdicts or escalate; never auto-merge",
            "trace": ["GitHub failed/cancelled runs via CLI helper", "scripts/factory/remediation.py"],
        },
        "guardrails": parse_guardrails(guardrails_text),
    }

def gh_helper(*args):
    try:
        out = subprocess.run([sys.executable, str(HELPER), "--repo", "chilly-factory-lean", *args],
                             capture_output=True, text=True, timeout=120)
        return json.loads(out.stdout) if out.returncode == 0 else None
    except Exception:
        return None

def gh_api(path):
    try:
        out = subprocess.run(["gh", "api", f"repos/alphaminds-ai/chilly-factory-lean/{path}"],
                             capture_output=True, text=True, timeout=120)
        return json.loads(out.stdout) if out.returncode == 0 else None
    except Exception:
        return None

def fetch_github():
    if os.environ.get("FACTORY_SNAPSHOT_GH") == "1":
        prs = gh_api("pulls?state=open&per_page=30")
        issues = gh_api("issues?state=open&per_page=30")
        runs = gh_api("actions/runs?per_page=20")
        return (
            [{"number": p["number"], "title": p["title"], "sha": p["head"]["sha"][:7]}
             for p in prs] if isinstance(prs, list) else None,
            [{"number": i["number"], "title": i["title"]}
             for i in issues if "pull_request" not in i] if isinstance(issues, list) else None,
            [{"id": r["id"], "name": r["name"], "status": r["status"],
              "conclusion": r["conclusion"], "branch": r["head_branch"],
              "sha": r["head_sha"][:7], "url": r["html_url"]}
             for r in runs.get("workflow_runs", [])] if isinstance(runs, dict) else None,
            (os.environ.get("GITHUB_SHA") or "")[:7] or None)
    prs, issues, runs = gh_helper("pr-list"), gh_helper("issue-list"), gh_helper("runs", "--per-page", "20")
    commits = gh_helper("commits", "--per-page", "1")
    head = None
    if isinstance(commits, list) and commits:
        head = str(commits[0].get("sha", ""))[:7] or None
    return prs, issues, runs, head

def main():
    stories = sorted(p.name for p in (ROOT / "stories").glob("STORY-*.md")) \
        if (ROOT / "stories").is_dir() else None
    try:
        metrics = list(csv.DictReader((ROOT / "metrics.csv").open()))
    except Exception:
        metrics = None
    try:
        defects = json.loads((ROOT / "policy/defects.json").read_text()).get("defects", [])
    except Exception:
        defects = None
    try:
        guardrails_text = (ROOT / "AGENTS.md").read_text()
    except Exception:
        guardrails_text = None
    prs, issues, runs, head = fetch_github()
    snap = build_snapshot(now=datetime.now(timezone.utc), stories=stories,
                          metrics=metrics, defects=defects, prs=prs, issues=issues,
                          runs=runs, guardrails_text=guardrails_text, source_head=head)
    out = ROOT / "wp-content/plugins/example-hello-v2/data/factory-status.json"
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(json.dumps(snap, indent=1))
    dead = snap["remediation"]["dead_letter"]
    print(f"snapshot {snap['generated_at']} head={snap['source_head']} stages=5 "
          f"dead_letter={'unknown' if dead is None else len(dead)} -> {out}")

if __name__ == "__main__":
    main()
