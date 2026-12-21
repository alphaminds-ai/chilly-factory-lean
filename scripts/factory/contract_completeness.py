#!/usr/bin/env python3
"""Contract completeness gate (Story 23).

Every story contract must explicitly cover visual, data, security,
unknown, stale and behavioural dimensions, or mark a dimension
``N/A because <reason>``. Missing, empty or reason-free N/A fails
closed: unknown never PASS, builder blind spots become contract text
before code, not reviewer findings after code.
"""
import pathlib
import re
import sys

DIMENSIONS = ("visual", "data", "security", "unknown", "stale", "behavioural")
MIN_LEN = 20
# Each dimension clause must name its own concern; pronounceable
# gibberish with no dimension keyword fails (class escape eececf8).
KEYWORDS = {
    "visual": ("visual", "mobile", "desktop", "screenshot", "light",
               "dark", "render", "surface", "overflow"),
    "data": ("data", "source", "record", "derived", "derive",
             "hardcoded", "value", "published", "live"),
    "security": ("security", "capability", "nonce", "secret", "escaped",
                 "auth", "fail-closed", "fail closed", "permission"),
    "unknown": ("unknown", "missing", "never", "invented"),
    "stale": ("stale", "snapshot", "timestamp", "older", "superseded",
              "labelled", "labeled"),
    "behavioural": ("test", "behavioural", "behavioral", "property",
                    "red test", "regression"),
}


def _gibberish(body):
    words = re.findall(r"[A-Za-z][A-Za-z'-]*", body.lower())
    if len(words) < 5 or len(set(words)) < 4:
        return True
    vowel_words = sum(1 for w in words if re.search(r"[aeiou]", w))
    return vowel_words / len(words) < 0.7


def _dimension_errors(text):
    errors = []
    for dim in DIMENSIONS:
        hits = re.findall(rf"^-\s*{dim}:\s*(.+)$", text, re.M | re.I)
        if len(hits) > 1:
            errors.append(f"{dim}: duplicate dimension clause")
        m = re.search(rf"^-\s*{dim}:\s*(.+)$", text, re.M | re.I)
        if not m:
            errors.append(f"{dim}: dimension missing from contract")
            continue
        body = m.group(1).strip()
        na = re.match(r"N/A\b(.*)$", body, re.I)
        if na:
            reason = na.group(1).strip(" .:-—")
            if (not reason.lower().startswith("because") or len(reason) < MIN_LEN
                    or len(set(reason.replace(" ", ""))) < 8):
                errors.append(f"{dim}: N/A needs 'because <reason>' (>= {MIN_LEN} chars)")
        elif len(body) < MIN_LEN:
            errors.append(f"{dim}: clause too short (< {MIN_LEN} chars)")
        if len(set(body.replace(" ", ""))) < 8:
            errors.append(f"{dim}: filler clause (too few distinct characters)")
        if _gibberish(body):
            errors.append(f"{dim}: gibberish clause (not plain words)")
        if not na and not any(k in body.lower() for k in KEYWORDS[dim]):
            errors.append(f"{dim}: clause names no {dim} concern "
                          f"(one of {', '.join(KEYWORDS[dim][:4])}...)")
    return errors


def check(text):
    """Return list of completeness errors; empty means complete."""
    errors = _dimension_errors(text)
    appr = re.search(r"^Approved:\s*Sohail\s+(\d{4}-\d{2}-\d{2})\b(.*)$",
                     text, re.M)
    if not appr or not (re.search(r'"[^"]{3,}"', appr.group(2))
                        or re.search(r"#\d+", appr.group(2))):
        errors.append("approval: need 'Approved: Sohail YYYY-MM-DD "
                      "\"<quoted instruction>\" and/or #issue' "
                      "(traceable reference, never self-approved; "
                      "reviewer verifies the reference)")
    if not re.search(r"^Risk:\s*(standard|high|low)\b", text, re.M | re.I):
        errors.append("risk: missing 'Risk: standard|high|low' line")
    if not re.search(r"^-\s*Forbidden:\s*.{20,}$", text, re.M | re.I):
        errors.append("forbidden: missing or too-short Forbidden clause")
    if "red test first" not in text.lower():
        errors.append("behavioural: contract must state red test first")
    if not re.search(r"^##\s*Evidence\b", text, re.M):
        errors.append("evidence: missing '## Evidence' section")
    for label in ("Approved:", "Risk:", "- Forbidden:", "## Evidence"):
        if len(re.findall(rf"^{label}", text, re.M)) > 1:
            errors.append(f"duplicate {label} line")
    if "first-pass" not in text.lower():
        errors.append("evidence: first-pass recording not stated "
                      "(metrics.csv, unknown stays unknown)")
    return errors


def _read_capped(path, root, cap=1024 * 1024):
    """Capped read; symlink escaping root or oversize fails closed."""
    resolved = path.resolve()
    if pathlib.Path(root).resolve() not in resolved.parents:
        return ""
    with resolved.open("rb") as fh:
        data = fh.read(cap + 1)
    return data.decode(errors="ignore") if len(data) <= cap else ""


def main(argv=None):
    argv = argv if argv is not None else sys.argv[1:]
    if argv[:1] == ["--stories-dir"]:
        d = pathlib.Path(argv[1] if len(argv) > 1 else "stories")
        argv, bad_names, seen_nums = [], [], {}
        for f in sorted(d.rglob("*")):
            if f.is_dir():
                continue
            if f.parent != d:
                bad_names.append(f"{f.relative_to(d)} (nested story file)")
                continue
            if f.suffix != ".md":
                bad_names.append(f"{f.name} (non-markdown story file)")
                continue
            m = re.match(r"STORY-(\d+)-[a-z0-9-]+\.md$", f.name)
            if not m:
                bad_names.append(f.name)  # STORY-24.md / story25-x.md evasion
                continue
            num = int(m.group(1))
            if num == 0:
                bad_names.append(f"{f.name} (story 0 evasion)")
                continue
            if num in seen_nums:
                bad_names.append(f"{f.name} (duplicate story {num})")
            seen_nums[num] = f.name
            if num >= 23:
                argv.append(str(f))
        for name in bad_names:
            print(f"CONTRACT INCOMPLETE {name}: non-canonical story "
                  "filename, want STORY-<n>-<slug>.md")
        if bad_names:
            print("contract completeness FAIL (filename evasion)")
            return 1
        if not argv:
            print("contract completeness FAIL: no story 23+ contract found")
            return 1
        # UI story (visual not N/A) makes the screenshot manifest
        # mandatory; omitting it is a fail, not a skip.
        ui = [a for a in argv
              if not re.search(r"^-\s*visual:\s*N/A\b",
                               _read_capped(pathlib.Path(a), d), re.M | re.I)]
        manifest = d.parent / "design" / "screenshot-manifest.json"
        if ui and not manifest.is_file():
            print(f"CONTRACT INCOMPLETE {ui[0]}: UI story needs "
                  f"{manifest} (4-view screenshot manifest, "
                  "policy-approved to change)")
            print("contract completeness FAIL (manifest missing)")
            return 1
    if not argv:
        print("usage: contract_completeness.py STORY.md [...]")
        return 2
    failed = 0
    for name in argv:
        errors = check(_read_capped(pathlib.Path(name),
                                     pathlib.Path(name).parent))
        for e in errors:
            print(f"CONTRACT INCOMPLETE {name}: {e}")
        failed += bool(errors)
    print("contract completeness PASS" if not failed
          else f"contract completeness FAIL ({failed} file(s))")
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
