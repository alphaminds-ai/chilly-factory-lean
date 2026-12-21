#!/usr/bin/env python3
"""Machine-checkable contract proof for specs/SPEC-<issue>.md.

High risk: requires/ensures/invariants/forbidden/failure(+rollback).
Low risk: requires/ensures/forbidden. Every clause maps in the Evidence
table to test:<path> (must exist), ci:<check>, or probe:<name>.
Weakening a clause vs --base needs --policy-approved. Fail closed.
"""
import argparse, pathlib, re, sys
sys.path.insert(0, str(pathlib.Path(__file__).parent))
import gates
CLAUSE = re.compile(r"^- ((?:requires|ensures|invariants|forbidden|failure)-\d+): ([^\n]+)$", re.M)
CI_CHECKS={"php-wpcs-and-unit","fast-security","playwright-e2e","gates"}
PROBES={"secret-scan","reviewer","reviewer-contract-correctness","reviewer-exact-head","playwright"}
HIGH_WORDS=("payment","login","supplier","security","auth","secret","checkout","provisioning","provider","pricing","credential","password","protected","scripts/factory",".github/workflows","agents.md")
EVID = re.compile(r"^\|\s*([a-z]+-\d+)\s*\|\s*(test|ci|probe):([^\s|]+)\s*\|", re.M)
HIGH = {"requires", "ensures", "invariants", "forbidden", "failure"}
LOW = {"requires", "ensures", "forbidden"}
METRICS = ("rework_rounds", "escaped_defects", "lead_time", "tokens")

def clauses(text): return dict(CLAUSE.findall(text))
def dupes(items):
    seen=set(); return [x for x in items if x in seen or seen.add(x)]

def check(path, root=None, base_text=None, policy_approved=False, acdsp=False):
    text = pathlib.Path(path).read_text(); root = pathlib.Path(root or ".")
    errors = gates.contract_errors(text, str(path)) if acdsp else []
    risks = re.findall(r"^Risk:\s*(high|low)\s*$", text, re.M)
    if not risks: return ["missing 'Risk: high|low'"]
    m = re.search(r"^Risk:\s*(high|low)\s*$", text, re.M)
    need = HIGH if m.group(1) == "high" else LOW
    found = clauses(text); kinds = {k.rsplit("-", 1)[0] for k in found}
    if len(risks)>1: errors.append("duplicate Risk line")
    for d in dupes([c for c,_ in CLAUSE.findall(text)]): errors.append(f"duplicate clause {d}")
    for cid in re.findall(r"^- ((?:requires|ensures|invariants|forbidden|failure)-\d+):\s*$", text, re.M):
        errors.append(f"{cid} empty clause")
    for d in dupes([c for c,_,_ in EVID.findall(text)]): errors.append(f"duplicate evidence {d}")
    for cid,val in found.items():
        if len(val.strip())<10: errors.append(f"{cid} clause text too short")
    if m.group(1)=="low" and any(w in text.lower() for w in HIGH_WORDS):
        errors.append("low risk but high-risk keywords present; use Risk: high")
    for k in sorted(need - kinds): errors.append(f"missing {k} clause")
    if m.group(1) == "high" and not any(
            "rollback" in v.lower() for k, v in found.items() if k.startswith("failure")):
        errors.append("failure clause must state rollback")
    evid = dict((c, (t, v)) for c, t, v in EVID.findall(text))
    for cid in found:
        if cid not in evid: errors.append(f"{cid} has no evidence mapping"); continue
        kind, ref = evid[cid]
        if kind == "ci" and ref not in CI_CHECKS: errors.append(f"{cid} unknown ci check {ref}")
        if kind == "probe" and ref not in PROBES: errors.append(f"{cid} unknown probe {ref}")
        if kind == "test":
            f,_,fn = ref.partition("::")
            fp = root / f
            resolved = fp.resolve(); tests_dir = (root/"tests").resolve()
            if f.startswith("/") or tests_dir not in resolved.parents or not fp.is_file():
                errors.append(f"{cid} evidence test invalid: {ref}")
            elif fn and not re.search(rf"def {re.escape(fn)}\b", fp.read_text()):
                errors.append(f"{cid} test not found: {ref}")
    for metric in METRICS:
        if len(re.findall(rf"^{metric}:", text, re.M))>1: errors.append(f"duplicate metric {metric}")
        if not re.search(rf"^{metric}:\s*(unknown|\d+.*)$", text, re.M):
            errors.append(f"missing metric {metric} (use unknown, never invent)")
    if base_text and not policy_approved:
        base = clauses(base_text)
        if re.search(r"^Risk:\s*high", base_text, re.M) and m.group(1)=="low":
            errors.append("risk downgrade without policy-approved")
        base_evid = dict((c,(t,v)) for c,t,v in EVID.findall(base_text))
        for cid, val in base.items():
            if found.get(cid) != val:
                errors.append(f"{cid} weakened/removed without policy-approved")
            if evid.get(cid) != base_evid.get(cid):
                errors.append(f"{cid} evidence changed without policy-approved")
    return errors

def main():
    p = argparse.ArgumentParser(); p.add_argument("spec")
    p.add_argument("--base"); p.add_argument("--policy-approved", action="store_true")
    p.add_argument("--root", default=".")
    p.add_argument("--acdsp", action="store_true", help="enforce Ask Check Decide Save Pick (changed contracts)")
    a = p.parse_args()
    errors = check(a.spec, root=a.root, policy_approved=a.policy_approved,
                   base_text=pathlib.Path(a.base).read_text() if a.base else None, acdsp=a.acdsp)
    for e in errors: print(f"CONTRACT FAIL: {e}")
    print("CONTRACT: PASS" if not errors else f"CONTRACT: FAIL ({len(errors)})")
    return 1 if errors else 0

if __name__ == "__main__": sys.exit(main())
