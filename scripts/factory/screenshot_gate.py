#!/usr/bin/env python3
"""Screenshot baseline manifest gate (Story 23).

A UI story's screenshot evidence is a manifest naming all four views
(desktop/mobile x light/dark) with sha256 per file. Missing view,
missing file or hash mismatch fails closed. Builder cannot quietly
swap a baseline image: hash change is visible in the manifest diff
and needs policy-approved like design/visual-baseline.json.
"""
import hashlib
import json
import pathlib
import sys

VIEWS = ("desktop-light", "desktop-dark", "mobile-light", "mobile-dark")


def check(manifest, root):
    """Return errors; empty means manifest complete and untampered."""
    errors = []
    views = manifest.get("views") or {}
    hashes = [v.get("sha256") for v in views.values() if isinstance(v, dict)]
    if len(hashes) != len(set(hashes)):
        errors.append("duplicate screenshot hash across views (same image reused)")
    for view in VIEWS:
        entry = views.get(view)
        if not isinstance(entry, dict):
            errors.append(f"{view}: missing from screenshot manifest")
            continue
        name, want = entry.get("file"), entry.get("sha256")
        if not name or not want:
            errors.append(f"{view}: file/sha256 missing")
            continue
        path = (pathlib.Path(root) / name).resolve()
        if pathlib.Path(root).resolve() not in path.parents:
            errors.append(f"{view}: screenshot path escapes manifest directory")
            continue
        if not path.is_file():
            errors.append(f"{view}: screenshot file missing {name}")
            continue
        data = path.read_bytes()
        if not data.startswith(b"\x89PNG\r\n\x1a\n"):
            errors.append(f"{view}: not a PNG file")
            continue
        got = hashlib.sha256(data).hexdigest()
        if got != want:
            errors.append(f"{view}: sha256 mismatch (baseline changed?)")
    for view in views:
        if view not in VIEWS:
            errors.append(f"{view}: unknown view in manifest")
    return errors


def main(argv=None):
    argv = argv if argv is not None else sys.argv[1:]
    if len(argv) != 1:
        print("usage: screenshot_gate.py MANIFEST.json")
        return 2
    path = pathlib.Path(argv[0])
    errors = check(json.loads(path.read_text()), path.parent)
    for e in errors:
        print(f"SCREENSHOT GATE FAIL: {e}")
    print("screenshot gate PASS" if not errors else "screenshot gate FAIL")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
