#!/usr/bin/env python3
"""Story 27 screenshot baseline: recording/reporting only, never blocking.

Records mobile/desktop light/dark PNGs in a manifest (sha256, bytes,
real decoded dimensions) and reports same/changed/unknown per view.
Missing, fake, corrupt or manifest-mismatched data is unknown, never
same/pass. Blocking enforcement parked (Sohail split 2026-12-21):
the CLI always exits 0. Baseline changes need the policy-approved
label (CI goalpost guard), so a builder cannot move it silently.
"""
from __future__ import annotations
import hashlib, json, re, struct, sys, zlib
from pathlib import Path

VIEWS = ("desktop-light", "desktop-dark", "mobile-light", "mobile-dark")
BASELINE = "design/screenshot-baseline.json"
_CHANNELS = {0: 1, 2: 3, 3: 1, 4: 2, 6: 4}
_SHA = re.compile(r"[0-9a-f]{64}")

def png_info(data):
    """(width, height) if data really decodes as a PNG, else None."""
    if not isinstance(data, (bytes, bytearray)) or data[:8] != b"\x89PNG\r\n\x1a\n":
        return None
    pos, ihdr, idat, seen_iend = 8, None, b"", False
    while pos + 12 <= len(data):
        (length,) = struct.unpack(">I", data[pos:pos + 4])
        kind, body = data[pos + 4:pos + 8], data[pos + 8:pos + 8 + length]
        if len(body) != length or pos + 12 + length > len(data):
            return None
        (crc,) = struct.unpack(">I", data[pos + 8 + length:pos + 12 + length])
        if crc != zlib.crc32(kind + body) & 0xffffffff:
            return None
        if ihdr is None and kind != b"IHDR":
            return None
        if kind == b"IHDR":
            if ihdr is not None or length != 13:
                return None
            ihdr = struct.unpack(">IIBBBBB", body)
        elif kind == b"IDAT":
            idat += body
        elif kind == b"IEND":
            seen_iend = True; break
        pos += 12 + length
    if ihdr is None or not idat or not seen_iend:
        return None
    width, height, depth, colour, comp, filt, interlace = ihdr
    if (width < 1 or height < 1 or colour not in _CHANNELS or comp or filt
            or interlace not in (0, 1) or depth not in (1, 2, 4, 8, 16)):
        return None
    if interlace:  # Adam7 scanline layout differs: unknown, not guessed
        return None
    try:
        raw = zlib.decompress(idat)
    except zlib.error:
        return None
    stride = 1 + (width * _CHANNELS[colour] * depth + 7) // 8
    if len(raw) != stride * height or any(raw[y * stride] > 4 for y in range(height)):
        return None
    return width, height

def _entry(path):
    try:
        data = Path(path).read_bytes()
    except OSError:
        return {"state": "unknown", "reason": "missing"}
    info = png_info(data)
    if info is None:
        return {"state": "unknown", "reason": "not-a-decodable-png"}
    return {"state": "recorded", "file": Path(path).name,
            "sha256": hashlib.sha256(data).hexdigest(), "bytes": len(data),
            "width": info[0], "height": info[1]}

def _duplicates(views):
    by_hash = {}
    for view in VIEWS:
        e = views.get(view) or {}
        if e.get("state") == "recorded":
            by_hash.setdefault(e["sha256"], []).append(view)
    return [{"sha256": h, "views": vs} for h, vs in sorted(by_hash.items()) if len(vs) > 1]

def _manifest(views):
    return {"version": 1, "mode": "report-only", "blocking": False,
            "views": views, "duplicate_hashes": _duplicates(views)}

def record(directory):
    """Manifest for <view>.png files in directory; unknown if absent/bad."""
    return _manifest({v: _entry(Path(directory) / f"{v}.png") for v in VIEWS})

def _valid(entry):
    return (isinstance(entry, dict) and entry.get("state") == "recorded"
            and isinstance(entry.get("sha256"), str)
            and _SHA.fullmatch(entry["sha256"]) is not None
            and all(isinstance(entry.get(k), int) and entry[k] > 0
                    for k in ("width", "height", "bytes")))

def verify(manifest, directory):
    """Re-check a manifest against files; any mismatch becomes unknown."""
    views = (manifest or {}).get("views") if isinstance(manifest, dict) else None
    out = {}
    for view in VIEWS:
        e = views.get(view) if isinstance(views, dict) else None
        name = e.get("file") if isinstance(e, dict) else None
        if not _valid(e) or name != f"{view}.png":  # basename only, no traversal
            out[view] = {"state": "unknown", "reason": "invalid-manifest-entry"}
            continue
        actual = _entry(Path(directory) / name)
        out[view] = e if all(actual.get(k) == e[k] for k in
                              ("state", "sha256", "width", "height", "bytes")) \
            else {"state": "unknown", "reason": "manifest-mismatch"}
    return _manifest(out)

def compare(baseline, current):
    """Diff report; unknown on either side is unknown, never same."""
    def side(m, v):
        e = (m.get("views") or {}).get(v) if isinstance(m, dict) else None
        return e if _valid(e) else None
    views, summary = {}, {"same": 0, "changed": 0, "unknown": 0}
    for view in VIEWS:
        b, c = side(baseline, view), side(current, view)
        if b is None or c is None:
            state, dim = "unknown", "unknown"
        else:
            state = "same" if b["sha256"] == c["sha256"] else "changed"
            dim = (b["width"], b["height"]) != (c["width"], c["height"])
        summary[state] += 1
        views[view] = {"state": state, "dimension_changed": dim,
                       "baseline": b, "current": c}
    dup = _duplicates({v: side(current, v) or {} for v in VIEWS})
    return {"mode": "report-only", "blocking": False, "views": views,
            "summary": summary, "duplicate_hashes": dup}

def baseline_change(changed_paths, labels):
    changed = BASELINE in (changed_paths or [])
    approved = "policy-approved" in (labels or [])
    return {"baseline_changed": changed, "policy_approved": approved,
            "silent_change": changed and not approved}

def _load(path):
    try:
        return json.loads(Path(path).read_text())
    except (OSError, ValueError):
        return None

def main(argv):
    args = dict(zip(argv[::2], argv[1::2])) if len(argv) % 2 == 0 else {}
    root = Path(__file__).resolve().parents[2]
    baseline = _load(args.get("--baseline", root / BASELINE))
    current = record(args["--current-dir"]) if "--current-dir" in args else None
    if "--record-dir" in args:
        print(json.dumps(record(args["--record-dir"]), indent=1, sort_keys=True))
    else:
        print(json.dumps(compare(baseline, current), indent=1, sort_keys=True))
    return 0  # report-only: bad/missing data is unknown, never a failure

if __name__ == "__main__":
    try:
        sys.exit(main(sys.argv[1:]))
    except Exception as exc:  # still report-only, truthfully unknown
        print(json.dumps({"mode": "report-only", "blocking": False,
                          "summary": {"same": 0, "changed": 0, "unknown": 4},
                          "error": type(exc).__name__}))
