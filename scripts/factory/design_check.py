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
    r"(?<![\w&])#[0-9a-fA-F]{3,8}\b|\b(?:rgb|rgba|hsl|hsla|oklch|oklab|lab|lch|"
    r"color-mix|linear-gradient|radial-gradient|conic-gradient|repeating-linear-gradient|repeating-radial-gradient|repeating-conic-gradient|light-dark|hwb|color)\s*\("
    r"|var\(\s*--[\w-]+\s*,"
    r"|(?<![\w-])(?:aliceblue|antiquewhite|aqua|aquamarine|azure|beige|bisque|black|blanchedalmond|blue|blueviolet|brown|burlywood|cadetblue|chartreuse|chocolate|coral|cornflowerblue|cornsilk|crimson|cyan|darkblue|darkcyan|darkgoldenrod|darkgray|darkgreen|darkgrey|darkkhaki|darkmagenta|darkolivegreen|darkorange|darkorchid|darkred|darksalmon|darkseagreen|darkslateblue|darkslategray|darkslategrey|darkturquoise|darkviolet|deeppink|deepskyblue|dimgray|dimgrey|dodgerblue|firebrick|floralwhite|forestgreen|fuchsia|gainsboro|ghostwhite|gold|goldenrod|gray|green|greenyellow|grey|honeydew|hotpink|indianred|indigo|ivory|khaki|lavender|lavenderblush|lawngreen|lemonchiffon|lightblue|lightcoral|lightcyan|lightgoldenrodyellow|lightgray|lightgreen|lightgrey|lightpink|lightsalmon|lightseagreen|lightskyblue|lightslategray|lightslategrey|lightsteelblue|lightyellow|lime|limegreen|linen|magenta|maroon|mediumaquamarine|mediumblue|mediumorchid|mediumpurple|mediumseagreen|mediumslateblue|mediumspringgreen|mediumturquoise|mediumvioletred|midnightblue|mintcream|mistyrose|moccasin|navajowhite|navy|oldlace|olive|olivedrab|orange|orangered|orchid|palegoldenrod|palegreen|paleturquoise|palevioletred|papayawhip|peachpuff|peru|pink|plum|powderblue|purple|rebeccapurple|red|rosybrown|royalblue|saddlebrown|salmon|sandybrown|seagreen|seashell|sienna|silver|skyblue|slateblue|slategray|slategrey|snow|springgreen|steelblue|tan|teal|thistle|tomato|turquoise|violet|wheat|white|whitesmoke|yellow|yellowgreen)(?![\\w-])", re.I)
ALLOW = {"assets/tokens.css", "theme.json",
         "assets/hero.svg"}  # artwork asset, DESIGN.md exemption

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
    for entry in settings.get("color", {}).get("palette", []):
        if not str(entry.get("color") or "").strip():
            findings.append(f"palette {entry.get('slug')} colour empty")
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
            values = []
            for raw in re.findall(r'"slug"\s*:\s*("(?:[^"\\]|\\.)*")', text):
                try:
                    values.append(json.loads(raw))
                except Exception:
                    values.append(raw)
            count = values.count(slug)
            if count != 1:
                findings.append(
                    f"{tpl.name}: exactly one {slug} part, found {count}")
    for folder in ("patterns", "parts"):
        for path in sorted((theme / folder).glob("*")):
            if path.is_file() and re.search(
                    r'"slug"\s*:\s*"(?:header|footer)"', path.read_text()):
                findings.append(
                    f"{folder}/{path.name}: header/footer part forbidden")
    for path in sorted(theme.rglob("*")):
        if path.suffix not in {".css", ".html", ".php", ".js", ".svg", ".json"}:
            continue
        rel = path.relative_to(theme).as_posix()
        if rel == "assets/tokens.css":
            body = re.sub(r"/\*.*?\*/", "", path.read_text(), flags=re.S)
            for decl in re.findall(
                    r"--[\w-]*shadow[\w-]*\s*:\s*([^;}]+)[;}]", body):
                if not re.fullmatch(
                        r"var\(\s*--wp--custom--shadow-(?:card|raised)\s*\)",
                        decl.strip()):
                    findings.append(
                        f"shadow second home in {rel}: {decl.strip()}")
            if re.search(r"(?<![\w-])box-shadow\s*:", body, re.I):
                findings.append(f"direct box-shadow in {rel}")
            continue
        if rel in ALLOW:
            continue
        body = re.sub(r"/\*.*?\*/", "", path.read_text(), flags=re.S)
        if path.suffix == ".css" and "\\" in body:
            findings.append(f"css escape in {rel}")
        for decl in re.findall(r"(?<![\w-])box-shadow\s*:\s*([^;}]+)",
                               body, re.I):
            if decl.strip() not in ("var(--chilly-shadow-card)", "none"):
                findings.append(
                    f"shadow second home in {rel}: {decl.strip()}")
        for hit in COLOUR.findall(body):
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
