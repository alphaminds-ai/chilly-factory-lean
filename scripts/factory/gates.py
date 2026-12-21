#!/usr/bin/env python3
"""Ask Check Decide Save Pick at every gate (policy/gates.json).
ASK = what question must this gate answer, who/what is asked, exact head/story named.
CHECK = evidence checked; unknown stays unknown; stale head does not count.
DECIDE = PASS / FAIL-repair / PARK-decision / DISCARD-rewrite.
SAVE = record saved where, with ids/links, no secret values.
PICK = next action picked, named owner/lane, no idle blocked work. Fail closed."""
import json, pathlib, re, sys
ROOT = pathlib.Path(__file__).resolve().parents[2]
GATE_IDS = ["contract", "build-local-verify", "ci-anti-gaming", "reviewer", "security",
            "policy-label", "merge", "staging-deploy", "smoke", "qa-4-views",
            "phone-acceptance", "metrics-policy-update"]
FIELDS = ("ask", "check", "decide", "save", "pick")
OUTCOMES = ("PASS", "FAIL-repair", "PARK-decision", "DISCARD-rewrite")
def validate(data):
    if not isinstance(data, dict): return ["gates policy is not an object"]
    errors, rules = [], data.get("decide_rules") or {}
    for k in FIELDS:
        if len(str((data.get("definitions") or {}).get(k, ""))) < 30:
            errors.append(f"definition {k} missing or too short")
    for o in OUTCOMES:
        if len(str(rules.get(o, ""))) < 30: errors.append(f"decide rule {o} missing/short")
    if "auto-approve" not in str(rules.get("PASS", "")):
        errors.append("PASS rule must state green auto-approve")
    if "Sohail" not in str(rules.get("PARK-decision", "")):
        errors.append("PARK-decision rule must park for Sohail")
    gates = data.get("gates")
    if not isinstance(gates, list): return errors + ["gates list missing"]
    ids = [g.get("id") for g in gates if isinstance(g, dict)]
    if ids != GATE_IDS: errors.append(f"gate ids must be exactly {GATE_IDS}, got {ids}")
    for g in gates:
        if not isinstance(g, dict): errors.append("gate is not an object"); continue
        for k in FIELDS:
            if len(str(g.get(k, "")).strip()) < 20:
                errors.append(f"gate {g.get('id', '?')} field {k} missing/short")
        for o in OUTCOMES:
            if o not in str(g.get("decide", "")):
                errors.append(f"gate {g.get('id', '?')} decide missing {o}")
    return errors
def decide(evidence, head=None, exact_head=None, needs_sohail=False, fixable=True):
    """One DECIDE. PASS only on PASS evidence at the exact head."""
    if needs_sohail: return "PARK-decision"
    if evidence == "PASS" and head and head == exact_head and head != "unknown":
        return "PASS"
    if evidence == "FAIL" and not fixable: return "DISCARD-rewrite"
    return "FAIL-repair"  # red, missing, unknown or stale: never PASS
def contract_errors(text):
    """Changed story contract: ACDSP section, policy reference, story ask.
    Old contracts are not rechecked (CI passes changed files only)."""
    errors = []
    if "policy/gates.json" not in text: errors.append("must reference policy/gates.json")
    if not re.search(r"(?im)^#{1,3}.*ask check decide save pick", text):
        errors.append("missing Ask Check Decide Save Pick section")
    if not re.search(r"(?im)^story ask:\s*\S.{19,}$", text):
        errors.append("missing story-specific 'Story ask:' line")
    for k in ("ASK", "CHECK", "DECIDE", "SAVE", "PICK"):
        if not re.search(rf"(?im)^-\s*{k}:\s*\S.{{19,}}$", text):
            errors.append(f"missing '- {k}:' line")
    return errors
def gate_status(policy, evidence):
    """Dashboard rows: policy text plus derived state; evidence maps gate
    id -> (state, detail), state pass|fail|unknown|parked. Missing = unknown."""
    if validate(policy): return None
    rows = []
    for g in policy["gates"]:
        state, detail = (evidence or {}).get(g["id"], ("unknown", "no source"))
        if state not in ("pass", "fail", "unknown", "parked"):
            state, detail = "unknown", f"bad state {state!r}"
        decision = {"pass": "PASS", "fail": "FAIL-repair",
                    "parked": "PARK-decision"}.get(state, "unknown (not PASS)")
        rows.append({**g, "state": state, "detail": str(detail), "decision": decision})
    return rows
def main(argv=None):
    argv = list(sys.argv[1:] if argv is None else argv)
    if argv[:1] == ["contract"]:
        errors = [f"{n}: {e}" for n in argv[1:]
                  for e in contract_errors(pathlib.Path(n).read_text())]
    else:
        try: errors = validate(json.loads((ROOT / "policy/gates.json").read_text()))
        except Exception as exc: errors = [f"policy/gates.json unreadable: {exc}"]
    for e in errors: print(f"gates FAIL: {e}")
    print("gates PASS: 12 gates, ask/check/decide/save/pick complete"
          if not errors else f"gates FAIL ({len(errors)})")
    return 1 if errors else 0
if __name__ == "__main__": sys.exit(main())
