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


def _dimension_errors(text):
    errors = []
    for dim in DIMENSIONS:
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
    return errors


def check(text):
    """Return list of completeness errors; empty means complete."""
    errors = _dimension_errors(text)
    if not re.search(r"^Approved:\s*Sohail\b", text, re.M):
        errors.append("approval: missing 'Approved: ... Sohail ...' line "
                      "(per-story or named batch, never self-approved)")
    if not re.search(r"^Risk:\s*(standard|high|low)\b", text, re.M | re.I):
        errors.append("risk: missing 'Risk: standard|high|low' line")
    if not re.search(r"^-\s*Forbidden:\s*.{20,}$", text, re.M | re.I):
        errors.append("forbidden: missing or too-short Forbidden clause")
    if "red test first" not in text.lower():
        errors.append("behavioural: contract must state red test first")
    if not re.search(r"^##\s*Evidence\b", text, re.M):
        errors.append("evidence: missing '## Evidence' section")
    if "first-pass" not in text.lower():
        errors.append("evidence: first-pass recording not stated "
                      "(metrics.csv, unknown stays unknown)")
    return errors


def main(argv=None):
    argv = argv if argv is not None else sys.argv[1:]
    if argv[:1] == ["--stories-dir"]:
        d = pathlib.Path(argv[1] if len(argv) > 1 else "stories")
        argv = [str(f) for f in sorted(d.glob("*"))
                if (m := re.match(r"(?i)story-(\d+)-.*\.md$", f.name))
                and int(m.group(1)) >= 23]
        if not argv:
            print("contract completeness FAIL: no story 23+ contract found")
            return 1
    if not argv:
        print("usage: contract_completeness.py STORY.md [...]")
        return 2
    failed = 0
    for name in argv:
        errors = check(pathlib.Path(name).read_text())
        for e in errors:
            print(f"CONTRACT INCOMPLETE {name}: {e}")
        failed += bool(errors)
    print("contract completeness PASS" if not failed
          else f"contract completeness FAIL ({failed} file(s))")
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
