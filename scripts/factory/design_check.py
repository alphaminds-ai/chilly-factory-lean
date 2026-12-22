"""Static DESIGN.md checker for the chilly-vanilla block theme.

Single checker path shared with the Site Builder MCP lane:
  python3 scripts/factory/design_check.py [repo-root]
Exit 0 pass, 1 fail with named findings. No network, no site calls.
Offline subset only: it does not replace validation against the
pinned official WordPress 6.6 theme.json schema in CI.
"""
import json, pathlib, re, sys

THEME = pathlib.Path("wp-content/themes/chilly-vanilla")
SCHEMA = "https://schemas.wp.org/wp/6.6/theme.json"
PALETTE = {"canvas", "surface", "surface-soft", "surface-hover",
           "ink", "muted", "line", "accent", "accent-ink"}
COLOUR = re.compile(
    r"(?<![\w&])#[0-9a-fA-F]{3,8}\b|\b(?:rgb|rgba|hsl|hsla|oklch|lab|lch|"
    r"color-mix|linear-gradient|radial-gradient|hwb|color)\s*\("
    r"|var\(\s*--[\w-]+\s*,"
    r"|(?<![\w-])(?:white|black|red|blue|green|grey|gray|yellow|"
    r"orange|purple|pink|brown)(?![\w-])", re.I)
ALLOW = {"assets/tokens.css", "theme.json"}

def check(root: pathlib.Path) -> list:
    theme, findings = root / THEME, []
    if not theme.is_dir():
        return [f"missing theme {THEME}"]
    try:
        data = json.loads((theme / "theme.json").read_text())
    except Exception as exc:
        return [f"theme.json invalid JSON: {exc}"]
    if data.get("$schema") != SCHEMA:
        findings.append(f"theme.json $schema must pin {SCHEMA}")
    if data.get("version") != 3:
        findings.append("theme.json version must be 3")
    settings = data.get("settings", {})
    slugs = {c.get("slug") for c in
             settings.get("color", {}).get("palette", [])}
    if not PALETTE <= slugs:
        findings.append(f"palette missing {sorted(PALETTE - slugs)}")
    if settings.get("shadow", {}).get("presets"):
        findings.append("shadow presets forbidden: single home is "
                        "settings.custom shadowCard/shadowRaised")
    custom = settings.get("custom", {})
    for key in ("radiusCard", "radiusControl",
                "shadowCard", "shadowRaised"):
        if not str(custom.get(key) or "").strip():
            findings.append(f"custom token {key} missing or empty")
    for part in data.get("templateParts", []):
        if not (theme / "parts" / f"{part.get('name')}.html").is_file():
            findings.append(f"template part file missing {part.get('name')}")
    for tpl in sorted((theme / "templates").glob("*.html")):
        text = tpl.read_text()
        for slug in ("header", "footer"):
            count = len(re.findall(r'"slug"\s*:\s*"'+slug+r'"', text))
            if count != 1:
                findings.append(
                    f"{tpl.name}: exactly one {slug} part, found {count}")
    for path in sorted(theme.rglob("*")):
        if path.suffix not in {".css", ".html", ".php"}:
            continue
        rel = path.relative_to(theme).as_posix()
        if rel in ALLOW:
            continue
        for hit in COLOUR.findall(path.read_text()):
            findings.append(f"hardcoded colour in {rel}: {hit}")
    return findings

def main() -> int:
    root = pathlib.Path(sys.argv[1] if len(sys.argv) > 1 else ".")
    findings = check(root)
    for finding in findings:
        print(f"FAIL {finding}")
    print("design-check PASS" if not findings
          else f"design-check FAIL ({len(findings)})")
    return 1 if findings else 0

if __name__ == "__main__":
    raise SystemExit(main())
