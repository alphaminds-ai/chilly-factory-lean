#!/usr/bin/env python3
"""Ask Check Decide Save Pick visual gate. Unknown never PASS."""
import json, pathlib, sys
def check(root, policy):
    errs = []
    for key in ("ask", "check", "decide", "save", "pick"):
        if not policy.get(key):
            errs.append(f"missing {key}")
    if policy.get("screenshot_artifact") is not True:
        errs.append("screenshot artifact not required")
    if policy.get("unknown_never_pass") is not True:
        errs.append("unknown must never pass")
    qa = (root / "qa-uiux/run.mjs").read_text()
    for clause in policy.get("qa_clauses", []):
        if clause not in qa:
            errs.append(f"QA clause missing: {clause}")
    workflow = (root / ".github/workflows/qa-uiux.yml").read_text()
    if "upload-artifact" not in workflow or "qa-uiux-screenshots" not in workflow:
        errs.append("screenshot artifact upload missing")
    for view in ("mobile-light", "mobile-dark", "tablet-light", "tablet-dark", "desktop-light", "desktop-dark"):
        if view not in qa:
            errs.append(f"view missing: {view}")
    css = (root / "wp-content/themes/chilly-lean/style.css").read_text()
    for tok in ("--bg-canvas", "--bg-surface", "--border-default", "--fg-primary", "--accent-primary", "--radius-ui-card", "--elevation-card"):
        if tok not in css:
            errs.append(f"semantic token missing: {tok}")
    import re
    for line in css.splitlines():
        if "--chilly" in line and (":root" in line or "color-scheme" in line):
            continue
        if re.search(r"#[0-9A-Fa-f]{3,8}\b", line) and "--" not in line.split("#")[0][-30:]:
            # token definition lines are allowed; component hex is not
            if not re.search(r"--[a-z-]+\s*:", line):
                errs.append(f"hardcoded color outside tokens: {line.strip()[:80]}")
    return errs
if __name__ == "__main__":
    root = pathlib.Path(__file__).resolve().parents[2]
    policy = json.loads((root / "policy/visual-gate.json").read_text())
    errs = check(root, policy)
    if errs:
        print("VISUAL ACDSP GATE FAIL")
        [print(" -", e) for e in errs]
        sys.exit(1)
    print("VISUAL ACDSP GATE PASS", len(policy["qa_clauses"]), "clauses")
