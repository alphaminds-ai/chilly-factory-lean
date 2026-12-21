#!/usr/bin/env python3
"""Policy-as-code gate: defect register mapping must be complete.

Story 23 hardening: unique DEF ids, clause long enough to be a real
contract clause, regression test file must exist, marker present,
register versioned with its rule. Every defect closed in future must
land here with clause -> test -> marker in the same cycle, or CI fails.
"""
import json
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]
ID_RE = re.compile(r"^DEF-\d+$")


def check(reg, root, base=None):
    """Return errors; empty means register complete and consistent."""
    errors = []
    if not isinstance(reg.get("version"), int) or isinstance(reg.get("version"), bool) or reg["version"] < 1:
        errors.append("register version missing or < 1")
    if len(str(reg.get("rule", "")).strip()) < 20:
        errors.append("register rule missing or too short")
    defects = reg.get("defects") or []
    if not defects:
        errors.append("empty defect register")
    seen = set()
    for d in defects:
        did = str(d.get("id", "?"))
        if not ID_RE.match(did):
            errors.append(f"{did}: id must match DEF-<number>")
        if did in seen:
            errors.append(f"{did}: duplicate defect id")
        seen.add(did)
        for k in ("name", "clause", "test", "marker"):
            if not str(d.get(k, "")).strip():
                errors.append(f"{did} missing {k}")
        if 0 < len(str(d.get("clause", "")).strip()) < 20:
            errors.append(f"{did} clause too short to be a contract clause")
        test = str(d.get("test", ""))
        if test and not test.startswith("tests/"):
            errors.append(f"{did} test must live under tests/: {test}")
        elif test and not (pathlib.Path(root) / test).is_file():
            errors.append(f"{did} test missing {test}")
        marker = str(d.get("marker", ""))
        if marker and not _marker_present(marker, root):
            errors.append(f"{did} marker not found in repo: {marker}")
    if base is not None:
        base_ids = {str(d.get("id")) for d in base.get("defects") or []}
        missing = base_ids - seen
        if missing:
            errors.append(f"defect register shrank vs base, missing {sorted(missing)}")
    return errors


def _marker_present(marker, root):
    root = pathlib.Path(root)
    for f in root.rglob("*"):
        if (f.is_file() and f.suffix in (".py", ".md", ".sh", ".yml", ".mjs")
                and "defects.json" not in str(f)
                and "factory-status" not in str(f)):
            try:
                if marker in f.read_text(errors="ignore"):
                    return True
            except OSError:
                continue
    return False


def main():
    reg = json.loads((ROOT / "policy/defects.json").read_text())
    base = None
    if len(sys.argv) > 2 and sys.argv[1] == "--base":
        base = json.loads(pathlib.Path(sys.argv[2]).read_text())
    errors = check(reg, ROOT, base=base)
    for e in errors:
        print(f"policy gate FAIL: {e}")
    if errors:
        return 1
    print(f"policy gate PASS: {len(reg['defects'])} defects mapped clause->test->marker")
    return 0


if __name__ == "__main__":
    sys.exit(main())
