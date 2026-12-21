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
import gates, metrics_report, remediation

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

_APPROVAL_RECORD = re.compile(
    r"(?i)^\s{0,3}(?:[-*]\s+)?(?:approved(?:\s+batch)?|approval)\s*:\s*"
    r"(?:approved\s+by\s+|by\s+)?Sohail\b")
_APPROVAL_NEGATED = re.compile(
    r"(?i)\b(?:has\s+not\s+approved|have\s+not\s+approved|not\s+approved|"
    r"not\s+given|no\s+approval|approval\s+(?:is\s+)?pending|"
    r"pending\s+approval|awaiting\s+(?:Sohail\s+)?approval|"
    r"must\s+be\s+approved|not\s+yet\s+approved|yet\s+to\s+approve|"
    r"did\s+not\s+approve|never\s+approved|"
    r"approval\s+(?:withheld|denied|required)|hasn'?t\s+approved)\b")

def parse_story_file(name, text):
    """Story 25: parse approval/risk strictly from the story file text.
    Only an explicit approval record line anchored at line start counts
    ("Approval: Sohail ...", "Approved: Sohail ...",
    "Approved batch: Sohail ..."). Design/evidence text such as
    "DESIGN-REQUIREMENTS.md approved by Sohail", and negated, pending
    or required forms, never count as Sohail approval."""
    m = re.match(r"STORY-(\d+)-(.+)\.md$", name or "")
    title = next((ln.lstrip("# ").strip() for ln in (text or "").splitlines()
                  if ln.startswith("#")), name or UNKNOWN)
    approved = any(_APPROVAL_RECORD.match(ln)
                   and not _APPROVAL_NEGATED.search(ln)
                   for ln in (text or "").splitlines())
    risk_m = re.search(r"(?im)^risk[: ]+\s*(high|standard)\b", text or "")
    return {"story": int(m.group(1)) if m else None,
            "slug": f"story-{m.group(1)}-{m.group(2)}" if m else UNKNOWN,
            "file": f"stories/{name}", "title": title,
            "approved": approved,
            "risk": risk_m.group(1).lower() if risk_m else UNKNOWN}

def _matches(record, story_no):
    title = str(record.get("title", ""))
    head = str(record.get("head", ""))
    return bool(re.search(rf"\bstory\s*{story_no}\b", title, re.I)
                or re.search(rf"story[-_]?{story_no}\b", head, re.I))

def approval_queue(stories, prs, issues, metrics):
    """Story 25: derive queue states from real records only.
    Any missing source -> items None (unknown, never empty/pass)."""
    if stories is None or prs is None or issues is None or metrics is None:
        return {"items": None, "awaiting": None,
                "trace": ["unknown: story/issue/PR/metrics source unavailable"]}
    metric_slugs = {str(m.get("story", "")) for m in metrics}
    items = []
    for s in stories:
        if isinstance(s, str):  # filename only: approval/risk unknown
            s = parse_story_file(s, "")
            s["approved"] = None
        no = s.get("story")
        pr = next((x for x in prs if no and _matches(x, no)), None)
        issue = next((x for x in issues if no and _matches(x, no)), None)
        blocked = any(r and ("blocked" in [str(l).lower() for l in (r.get("labels") or [])]
                             or "blocked" in str(r.get("title", "")).lower())
                      for r in (pr, issue))
        flag = ""
        if pr and s.get("risk") != "standard":
            labels = pr.get("labels")
            if labels is not None and "policy-approved" in labels:
                flag = ("policy-approved label present; exact-head binding "
                        "unknown from label alone")
            else:
                flag = (f"needs Sohail policy approval, exact head "
                        f"{pr.get('sha', UNKNOWN)}")
        if blocked:
            state = "blocked"
        elif pr or issue:
            state = "active" if s.get("approved") else "awaiting-approval"
        elif s.get("slug") in metric_slugs:
            # Recorded done outranks a missing in-file approval record:
            # merged stories must not reappear as awaiting approval.
            state = "done"
        elif s.get("approved") is False:
            state = "awaiting-approval"
        elif s.get("approved"):
            state = "approved"
        else:
            state = UNKNOWN
        trace = [s.get("file", UNKNOWN)]
        if issue: trace.append(f"issue #{issue['number']}")
        if pr: trace.append(f"PR #{pr['number']} @ {pr.get('sha', UNKNOWN)}")
        if state == "done":
            trace.append("metrics.csv row recorded; deploy/smoke not proven "
                         "by this snapshot")
        items.append({"story": no, "title": s.get("title", UNKNOWN),
                      "state": state, "risk": s.get("risk", UNKNOWN),
                      "flag": flag, "trace": "; ".join(trace)})
    awaiting = [i["story"] for i in items
                if i["state"] == "awaiting-approval"
                or i["flag"].startswith("needs Sohail")]
    return {"items": items, "awaiting": awaiting,
            "trace": ["stories/STORY-*.md approval+risk lines",
                      "GitHub open issues/PRs via CLI helper",
                      "metrics.csv story rows"]}

def run_text(r):
    return (f"{r['name']} #{r['id']} {r.get('conclusion') or r.get('status')}"
            f" ({r.get('branch')}) @ {r.get('sha', UNKNOWN)}") if r else UNKNOWN

def _run_evidence(run, source_head, label):
    """Record only, never proof: status stays unknown whatever the run
    says, because this snapshot file is builder-editable. The detail
    names the exact run id/head/branch so a reader can check GitHub;
    a run not at the full exact source head is labelled stale."""
    if not run:
        return ("unknown", f"no {label} run in snapshot source")
    sha = str(run.get("sha", ""))
    exact = bool(gates.FULL_HEAD.match(sha)) and sha == str(source_head or "")
    bound = "at exact source head" if exact else "stale/prefix-only head, not exact"
    return ("unknown", f"record only, not proof ({bound}): {run_text(run)}")

def build_snapshot(*, now, stories, metrics, defects, prs, issues, runs,
                   guardrails_text, source_head, gates_policy=None):
    status = {k: ("ok" if v is not None else UNKNOWN) for k, v in
              dict(stories=stories, metrics=metrics, defects=defects, prs=prs,
                   issues=issues, runs=runs, guardrails=guardrails_text,
                   source_head=source_head, gates=gates_policy).items()}
    failed = [r for r in runs if r.get("conclusion") in ("failure", "cancelled")] if runs else []
    deploy = next((r for r in runs if r.get("name") == "Staging Deploy (test2 only)"), None) if runs else None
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
    qa_run = next((r for r in runs if r.get("name") == "QA UIUX functional (test2 only)"), None) if runs else None
    labelled = [p["number"] for p in prs if "policy-approved" in (p.get("labels") or [])] if prs else []
    unknown_why = {"build-local-verify": "local verify result not in snapshot source",
        "reviewer": "reviewer verdict comments not in snapshot source",
        "security": "security verdict comments not in snapshot source",
        "merge": "merge state not proven by snapshot source",
        "smoke": "smoke detail inside deploy run, not separate snapshot evidence",
        "phone-acceptance": "no phone verdict in snapshot source; unknown never PASS"}
    gate_evidence = {k: ("unknown", v) for k, v in unknown_why.items()}
    gate_evidence.update({
        "contract": ("unknown", f"{len(stories)} story contracts; approval per story in queue, not PASS here" if stories is not None else "stories source unavailable"),
        "ci-anti-gaming": _run_evidence(ci, source_head, "CI") if runs is not None else ("unknown", "runs source unavailable"),
        "policy-label": ("unknown", f"label on PR {labelled}; exact-head binding unknown from label alone" if labelled else "no policy-approved label in snapshot source"),
        "staging-deploy": _run_evidence(deploy, source_head, "staging") if runs is not None else ("unknown", "runs source unavailable"),
        "qa-4-views": _run_evidence(qa_run, source_head, "QA") if runs is not None else ("unknown", "runs source unavailable"),
        "metrics-policy-update": ("unknown", f"metrics rows {len(metrics) if metrics is not None else UNKNOWN}, defects {len(defects) if defects is not None else UNKNOWN}; recording shown, not PASS")})
    return {
        "gates_acdsp": gates.gate_status(gates_policy, gate_evidence) if gates_policy else None,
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
            "metrics_summary": metrics_report.summarize(metrics, {
                (s.get("slug") if isinstance(s, dict)
                 else Path(str(s)).stem).lower()
                for s in stories} if stories else set())
                if metrics is not None else UNKNOWN,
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
        "approval_queue": approval_queue(stories, prs, issues, metrics),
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
            [{"number": p["number"], "title": p["title"], "sha": p["head"]["sha"],
              "head": p["head"]["ref"], "state": p["state"], "url": p["html_url"],
              "labels": [l["name"] for l in p.get("labels", [])]}
             for p in prs] if isinstance(prs, list) else None,
            [{"number": i["number"], "title": i["title"], "state": i["state"],
              "url": i["html_url"],
              "labels": [l["name"] for l in i.get("labels", [])]}
             for i in issues if "pull_request" not in i] if isinstance(issues, list) else None,
            [{"id": r["id"], "name": r["name"], "status": r["status"],
              "conclusion": r["conclusion"], "branch": r["head_branch"],
              "sha": r["head_sha"], "url": r["html_url"]}
             for r in runs.get("workflow_runs", [])] if isinstance(runs, dict) else None,
            (os.environ.get("GITHUB_SHA") or "") or None)
    prs, issues, runs = gh_helper("pr-list"), gh_helper("issue-list"), gh_helper("runs", "--per-page", "20")
    if isinstance(prs, list):
        # Helper pr-list truncates sha to 7 chars and omits labels; the
        # exact-head flag must carry the full 40-char head, so enrich
        # each PR from pr-view (full sha + labels). If that fails the
        # exact head is unknown, never the truncated prefix.
        enriched = []
        for p in prs:
            view = gh_helper("pr-view", str(p.get("number")))
            if isinstance(view, dict) and view.get("sha"):
                p = {**p, "sha": view["sha"], "labels": view.get("labels")}
            else:
                p = {**p, "sha": UNKNOWN}
            enriched.append(p)
        prs = enriched
    commits = gh_helper("commits", "--per-page", "1")
    head = None
    if isinstance(commits, list) and commits:
        head = str(commits[0].get("sha", "")) or None  # helper truncates: prefix, not exact
    return prs, issues, runs, head

def main():
    stories = [parse_story_file(p.name, p.read_text(errors="replace"))
               for p in sorted((ROOT / "stories").glob("STORY-*.md"))] \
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
    try:
        gates_policy = json.loads((ROOT / "policy/gates.json").read_text())
        if gates.validate(gates_policy):
            gates_policy = None
    except Exception:
        gates_policy = None
    prs, issues, runs, head = fetch_github()
    snap = build_snapshot(now=datetime.now(timezone.utc), stories=stories,
                          metrics=metrics, defects=defects, prs=prs, issues=issues,
                          runs=runs, guardrails_text=guardrails_text, source_head=head, gates_policy=gates_policy)
    out = ROOT / "wp-content/plugins/example-hello-v2/data/factory-status.json"
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(json.dumps(snap, indent=1))
    dead = snap["remediation"]["dead_letter"]
    print(f"snapshot {snap['generated_at']} head={snap['source_head']} stages=5 "
          f"dead_letter={'unknown' if dead is None else len(dead)} -> {out}")

if __name__ == "__main__":
    main()
