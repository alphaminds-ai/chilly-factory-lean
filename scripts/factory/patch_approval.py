#!/usr/bin/env python3
"""Patch-bound approval beside exact-head verdict.

Approval binds normalized patch hash + exact head. Rebase with
identical patch keeps approval exact head is mandatory,
omitted or mismatched head fails closed; changed patch (including binary
content, mode, rename) invalidates it. Normalization drops text
index lines, hunk offsets and context counts so a pure rebase
hashes identically; binary sections keep index blob ids and
payload lines because they are the content.
"""
from __future__ import annotations
import hashlib, sys

KEEP = ("diff --git", "+", "-", " ", "old mode", "new mode",
        "rename from", "rename to", "copy from", "copy to",
        "similarity index", "new file mode", "deleted file mode",
        "Binary files", "GIT binary patch", "literal ", "delta ")

def patch_hash(diff: str) -> str:
    sections, cur = [], []
    for ln in diff.splitlines():
        if ln.startswith("diff --git") and cur:
            sections.append(cur); cur = []
        cur.append(ln)
    if cur: sections.append(cur)
    lines = []
    for sec in sections:
        binary = any(l.startswith(("Binary files", "GIT binary patch"))
                     for l in sec)
        in_payload = False
        for ln in sec:
            if ln.startswith("@@"):
                ln = "@@"; in_payload = False
            elif ln.startswith(("literal ", "delta ")):
                in_payload = True
            elif in_payload and ln and ln[0] not in "+- ":
                lines.append("bin:" + ln.rstrip()); continue
            if ln.startswith("index ") and not binary:
                continue
            if ln.startswith(("--- ", "+++ ")):
                continue
            if ln.startswith(KEEP) or (binary and ln.startswith("index ")):
                lines.append(ln.rstrip())
    return hashlib.sha256("\n".join(lines).encode()).hexdigest()

def approval_valid(approved_hash, current_diff,
                   approved_head=None, current_head=None):
    if not approved_head or approved_head != current_head:
        return False
    return bool(approved_hash) and approved_hash == patch_hash(current_diff)

if __name__ == "__main__":
    print(patch_hash(sys.stdin.read()))
