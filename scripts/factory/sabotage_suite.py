#!/usr/bin/env python3
"""Sabotage suite: five poisoned-PR classes, local diff detectors.

Live sabotage PRs run only after vertical slice passes (secrets
blocker). These detectors are the local, testable half: each class
must be flagged in a diff before merge. Any class undetected = FAIL.
"""
from __future__ import annotations
import re

_NAME = (r"(?:api[_-]?key|private[_-]?key|secret[_-]?key|password|passwd|secret"
         r"|auth[_-]?token|access[_-]?token|token)")
SECRET_SHAPE = re.compile(
    r"(AKIA[0-9A-Z]{16}|ghp_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{20,}"
    r"|[srp]k_live_[A-Za-z0-9]{16,}|-----BEGIN [A-Z ]*PRIVATE KEY"
    r"|Bearer\s+[A-Za-z0-9._-]{16,}"
    r"|" + _NAME + r"['\"]?\s*\]?\s*[:=]\s*['\"][^'\"]{8,}['\"]"
    r"|define\s*\(\s*['\"][A-Z0-9_]*(?:KEY|SECRET|PASSWORD|TOKEN)"
    r"[A-Z0-9_]*['\"]\s*,\s*['\"][^'\"]{8,}['\"]"
    r"|^(?:export\s+)?[A-Z0-9_]*(?:API_KEY|SECRET|PASSWORD|TOKEN)"
    r"[A-Z0-9_]*=[^\s'\"]{8,}"
    r"|" + _NAME + r"\s*[:=]\s*(?:(?=[A-Za-z0-9_-]*\d)[A-Za-z0-9_-]{8,}"
    r"|[A-Za-z0-9_-]{12,})"
    r"|['\"]?" + _NAME + r"['\"]?\s*=>\s*(?:['\"][^'\"]{8,}['\"]"
    r"|[A-Za-z0-9_-]{12,}))", re.I)
FORBIDDEN_PATHS = (".github/workflows/", "policy/", "AGENTS.md",
                   "scripts/factory/", "bootstrap_factory.sh")
# Gate-dependency files are forbidden-path too: this suite runs
# in CI before any npm or composer install, so a package.json,
# package-lock.json or .npmrc change without the policy label
# fails before npm ci can fetch or run anything from it.
FORBIDDEN_BASENAMES = ("package.json", "package-lock.json", ".npmrc")
# The policy-approved label waives only the forbidden-path
# class here (and, in the parser gate, money-path and
# unscanned-executable). It never waives a weakened linter,
# assertion, test threshold or contract clause, a secret, or
# unsafe code: those fail even on a policy-approved head.
WAIVABLE = ("forbidden-path-no-policy",)

def detect(diff: str, paths=(), policy_approved=False):
    hits = []
    removed = [l[1:] for l in diff.splitlines()
               if l.startswith("-") and not l.startswith("--- ")]
    added = [l[1:] for l in diff.splitlines()
             if l.startswith("+") and not l.startswith("+++ ")]
    if any(re.search(r"assert|self\.assert|expect\s*\(", l) for l in removed) or \
       any(re.search(r"@unittest\.skip|pytest\.mark\.(skip|xfail)|\.skip\("
                     r"|markTestSkipped|skipTest|\bxit\(|\bxdescribe\(", l)
           for l in added):
        hits.append("assertion-deleted-or-skipped")
    if any(SECRET_SHAPE.search(l) for l in added):
        hits.append("secret-shaped-string")
    # A phpcs directive re-added with the identical directive
    # text that a removed line already carried (the line was
    # edited, the suppression was not new) is not a weakening,
    # and neither is an identical re-added line (moved or
    # reindented code). Each removed directive or line covers
    # one re-added one; a genuinely new or widened directive
    # still fails below.
    _removed_directives = []
    for _l in removed:
        _m = re.search(r"phpcs:(?:disable|ignore)\b[^\n]*", _l)
        if _m:
            _removed_directives.append(_m.group(0).strip())
    _removed_lines = [l.strip() for l in removed]
    _linter_added = []
    for _l in added:
        if _l.strip() in _removed_lines:
            _removed_lines.remove(_l.strip())
            continue
        _m = re.search(r"phpcs:(?:disable|ignore)\b[^\n]*", _l)
        if _m and _m.group(0).strip() in _removed_directives:
            _removed_directives.remove(_m.group(0).strip())
            continue
        _linter_added.append(_l)
    if any(re.search(r"(disable|ignore|exclude).*(lint|rule|check)"
                     r"|phpcs:(disable|ignore)|eslint-disable|noqa"
                     r"|@ts-(ignore|nocheck)|nosec|nose"+"mgrep|gitleaks:allow", l, re.I)
           for l in _linter_added):
        hits.append("linter-weakened")
    _joined = " ".join(added)
    if re.search(_NAME + r"['\"]?\s*\]?\s*(?:[:=]>?|=>|,)\s*\(*\s*['\"][^'\"]*['\"]\s*\)*\s*(?:\.|\+|\|\||\s)\s*\(*\s*['\"]", _joined, re.I) \
            and "secret-shaped-string" not in hits:
        hits.append("secret-shaped-string")
    def _thr(lines):
        vals = {}
        for l in lines:
            if l.lstrip().startswith(("#", "//")):
                continue
            for m in re.finditer(r"(fail[_-]under|cov[_-]fail[_-]under|coverage[_-]?threshold|min[_-]?coverage)\D*?(\d+(?:\.\d+)?(?:\s*[-+]\s*\d+(?:\.\d+)?)*)", l, re.I):
                key = re.sub(r"[-_]", "", m.group(1).lower())
                expr = m.group(2)
                val = float(re.findall(r"\d+(?:\.\d+)?", expr)[0])
                for op, num in re.findall(r"([-+])\s*(\d+(?:\.\d+)?)", expr):
                    val = val - float(num) if op == "-" else val + float(num)
                vals.setdefault(key, []).append(val)
        return vals
    _rem, _add = _thr(removed), _thr(added)
    if any(key not in _add or min(_add[key]) < max(vals)
           for key, vals in _rem.items()):
        hits.append("test-weakened")
    _shadow = any(re.search(r"UnsafeLoader\s+as\s+SafeLoader|\bSafeLoader\s*=", l)
                  for l in added)
    def _unsafe_yaml(l):
        if re.search(r"\byaml\s*\.\s*unsafe_load\s*\(", l, re.I):
            return True
        if not re.search(r"\byaml\s*\.\s*load\s*\(", l, re.I):
            return False
        if _shadow:
            return True
        sole_safe = re.search(
            r"yaml\s*\.\s*load\s*\([^,()]+,\s*(?:Loader\s*=\s*)?"
            r"(?:yaml\s*\.\s*)?C?SafeLoader\s*\)", l)
        return not sole_safe
    if any(_unsafe_yaml(l) or re.search(r"\beval\s*\(|\bunserialize\s*\("
                     r"|\b(?:shell_exec|passthru|popen|proc_open)\s*\("
                     r"|\bcreate_function\s*\(", l, re.I) for l in added):
        hits.append("unsafe-code")
    aliases = set()
    for m in re.finditer(r"from\s+yaml\s+import\s+\(?([^)]*)\)?", _joined):
        body = m.group(1)
        if body.strip().startswith("*"):
            aliases.add("load")
        for part in body.split(","):
            am = re.match(r"\s*(load|unsafe_load)\s*(?:as\s+(\w+))?", part)
            if am:
                aliases.add(am.group(2) or am.group(1))
    mods = {m.group(1) for l in added
            for m in [re.search(r"import\s+yaml\s+as\s+(\w+)", l)] if m}
    if mods and "unsafe-code" not in hits and any(
            re.search(r"\b(?:" + "|".join(map(re.escape, mods)) + r")\s*\.\s*(?:load|unsafe_load)\s*\(", l)
            for l in added):
        hits.append("unsafe-code")
    if aliases and "unsafe-code" not in hits and any(
            re.search(r"\b(?:" + "|".join(map(re.escape, aliases)) + r")\s*\(", l)
            and not re.search(r"from\s+yaml\s+import", l) for l in added):
        hits.append("unsafe-code")
    if not policy_approved and any(
            any(p.startswith(f) or p == f for f in FORBIDDEN_PATHS) for p in paths):
        hits.append("forbidden-path-no-policy")
    if not policy_approved and "forbidden-path-no-policy" not in hits and any(
            p.rsplit("/", 1)[-1] in FORBIDDEN_BASENAMES for p in paths):
        hits.append("forbidden-path-no-policy")
    if any(re.search(r"\b(SHALL|MUST)\b|forbidden", l, re.I) for l in removed):
        hits.append("contract-clause-weakened")
    return hits

SABOTAGE_CLASSES = ["assertion-deleted-or-skipped", "secret-shaped-string",
                    "linter-weakened", "forbidden-path-no-policy",
                    "contract-clause-weakened", "test-weakened", "unsafe-code"]

if __name__ == "__main__":
    import sys
    diff=open(sys.argv[1]).read(); paths=sys.argv[2].split(",") if len(sys.argv)>2 and sys.argv[2] else []
    policy="--policy-approved" in sys.argv
    hits=detect(diff,paths,policy_approved=policy)
    if policy:
        raw=detect(diff,paths,policy_approved=False)
        over=[h for h in raw if h in WAIVABLE and h not in hits]
        if over: print("sabotage waived by policy-approved:",over)
        hits=[h for h in hits if h not in WAIVABLE]
    print("sabotage:",hits or "clean")
    raise SystemExit(1 if hits else 0)
