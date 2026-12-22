#!/usr/bin/env python3
"""Ask Check Decide Save Pick visual gate. Unknown never PASS."""
import json, pathlib, sys
def colour_errors(css):
    import re
    errs = []
    css_nc = re.sub(r"/\*.*?\*/", "", css, flags=re.S)
    for prop, val in re.findall(r"([a-zA-Z-]+)\s*:\s*([^;{}]+)", css_nc):
        if prop.startswith("--"):
            continue
        if re.search(r"#[0-9A-Fa-f]{3,8}\b|\brgba?\(|\bhsla?\(", val, re.I):
            errs.append(f"hardcoded colour outside tokens: {prop}:{val.strip()[:60]}")
    return errs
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
        if css.count(f"var({tok})") < 1:
            errs.append(f"semantic token unused: {tok}")
    import re
    # Declaration-level: colour literals only inside custom
    # property (token) values. Named colours are out of scope
    # by policy; hex, rgb() and hsl() are banned in components.
    errs += colour_errors(css)
    try:
        tj = json.loads((root / "wp-content/themes/chilly-lean/theme.json").read_text())
    except Exception as e:
        errs.append(f"theme.json invalid JSON: {e}"); tj = {}
    if tj.get("version") != 3: errs.append("theme.json version must be 3")
    for k in ("settings", "styles", "templateParts"):
        if k not in tj: errs.append(f"theme.json missing {k}")
    slugs = [c.get("slug") for c in tj.get("settings", {}).get("color", {}).get("palette", [])]
    for slug in ("yellow", "ink", "paper", "surface", "line", "muted"):
        if slug not in slugs: errs.append(f"theme.json palette missing {slug}")
    for part in ("templates/index.html", "parts/header.html", "parts/footer.html"):
        if not (root / "wp-content/themes/chilly-lean" / part).exists():
            errs.append(f"theme part missing {part}")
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
