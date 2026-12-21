#!/usr/bin/env python3
"""Screenshot baseline manifest gate (Story 23).

A UI story's screenshot evidence is a manifest naming all four views
(desktop/mobile x light/dark) with sha256 per file. Missing view,
missing file or hash mismatch fails closed. Builder cannot quietly
swap a baseline image: hash change is visible in the manifest diff
and needs policy-approved like design/visual-baseline.json.
"""
import binascii
import hashlib
import json
import pathlib
import struct
import sys
import zlib


def png_dimensions(data):
    """Decode PNG structure; return (w, h) or None if not a real PNG.

    Magic bytes alone prove nothing (class escape eececf8): every
    chunk CRC must verify, IHDR first, IDAT must zlib-decompress to
    exactly height scanlines, IEND must terminate the file.
    """
    if len(data) > 10 * 1024 * 1024:
        return None  # screenshot file cap; decompression-bomb guard
    if not data.startswith(b"\x89PNG\r\n\x1a\n"):
        return None
    pos, dims, idat, seen_iend, seen_plte, seen_idat = 8, None, b"", False, False, False
    while pos + 8 <= len(data):
        (length,) = struct.unpack(">I", data[pos:pos + 4])
        kind, payload = data[pos + 4:pos + 8], data[pos + 8:pos + 8 + length]
        if len(payload) != length or pos + 12 + length > len(data):
            return None
        (crc,) = struct.unpack(">I", data[pos + 8 + length:pos + 12 + length])
        if binascii.crc32(kind + payload) & 0xFFFFFFFF != crc:
            return None
        if dims is None and kind != b"IHDR":
            return None
        if kind == b"IHDR":
            if length != 13 or dims is not None:
                return None  # duplicate IHDR
            w, h, depth, colour, comp, filt, inter = struct.unpack(
                ">IIBBBBB", payload)
            if not (300 <= w <= 4096 and 200 <= h <= 8192):
                return None  # dimension caps before any decompression
            if depth not in (8, 16) or comp != 0 or filt != 0 or inter != 0:
                return None
            dims = (w, h, depth, colour)
        elif kind == b"PLTE":
            if seen_idat or length % 3 or length == 0:
                return None
            seen_plte = True
        elif kind == b"IDAT":
            seen_idat = True
            idat += payload
        elif kind == b"IEND":
            if length != 0:
                return None
            seen_iend = pos + 12 + length == len(data)
            break
        pos += 12 + length
    if not dims or not idat or not seen_iend:
        return None
    w, h, depth, colour = dims
    channels = {0: 1, 2: 3, 3: 1, 4: 2, 6: 4}.get(colour)
    valid_depth = {0: (8, 16), 2: (8, 16), 3: (8,), 4: (8, 16), 6: (8, 16)}
    if channels is None or depth not in valid_depth[colour]:
        return None
    if colour == 3 and not seen_plte:
        return None
    expected = h * (1 + w * channels * depth // 8)
    if expected > 64 * 1024 * 1024:
        return None
    try:
        obj = zlib.decompressobj()
        raw = obj.decompress(idat, expected + 1)
    except zlib.error:
        return None
    if not obj.eof or obj.unused_data:
        return None  # truncated Adler-32 or trailing garbage
    if len(raw) != expected:
        return None
    stride = 1 + w * channels * depth // 8
    if any(raw[i * stride] > 4 for i in range(h)):
        return None  # scanline filter bytes must be 0-4
    return (w, h)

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
        with path.open("rb") as fh:
            data = fh.read(10 * 1024 * 1024 + 1)  # hard cap at load
        if len(data) > 10 * 1024 * 1024:
            errors.append(f"{view}: screenshot file over 10 MiB cap")
            continue
        dims = png_dimensions(data)
        if dims is None:
            errors.append(f"{view}: not a decodable PNG "
                          "(chunk CRC/IHDR/IDAT/IEND check failed)")
            continue
        if entry.get("width") != dims[0] or entry.get("height") != dims[1]:
            errors.append(f"{view}: manifest dimensions "
                          f"{entry.get('width')}x{entry.get('height')} "
                          f"!= PNG {dims[0]}x{dims[1]}")
            continue
        if view.startswith("desktop") and dims[0] < 1024:
            errors.append(f"{view}: desktop width {dims[0]} < 1024")
            continue
        if view.startswith("mobile") and dims[0] > 600:
            errors.append(f"{view}: mobile width {dims[0]} > 600")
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
    with path.open("rb") as fh:
        raw = fh.read(1024 * 1024 + 1)
    if len(raw) > 1024 * 1024:
        print("SCREENSHOT GATE FAIL: manifest over 1 MiB cap")
        return 1
    errors = check(json.loads(raw), path.parent)
    for e in errors:
        print(f"SCREENSHOT GATE FAIL: {e}")
    print("screenshot gate PASS" if not errors else "screenshot gate FAIL")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
