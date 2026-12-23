#!/usr/bin/env python3
"""Story 140: risk-tiered supplier-secrecy and money-safety CI gate.

Not a plain text search. The gate (1) classifies a change as high
risk from its paths and content, (2) tracks taint from sensitive
sources (raw supplier cost, supplier keys, activation secrets,
personal data) through variable assignments, and (3) fails when a
tainted value or a sensitive field reaches a sink: a public
response, a language-model tool, a log line, or a partner/customer
screen. High-risk pull requests additionally require the
policy-approved label, which the factory only applies after green
checks plus independent reviewer and security PASS on the exact
head, so high-risk work cannot auto-merge without those verdicts.

Unknown is never PASS: an unreadable diff or file fails closed.
"""
from __future__ import annotations

import argparse
import re
import subprocess
import sys
from pathlib import Path

# --- Risk tiers -------------------------------------------------------
HIGH_RISK_WORDS = (
    "schema", "migration", "payout", "refund", "supplier", "wallet",
    "ledger", "checkout", "provisioning", "payment", "pricing",
    "credential", "secret", "activation",
)
HIGH_RISK_PATHS = (".github/workflows/", "scripts/factory/", "policy/",
                   "AGENTS.md")
# Content that makes any file high risk even if its path looks tame.
HIGH_RISK_CONTENT = re.compile(
    r"CREATE\s+TABLE|ALTER\s+TABLE|dbDelta|register_rest_route|wp_ajax_"
    r"|->\s*(charges|payouts|refunds)\b|\bprovision\w*\s*\("
    r"|\b(wallet|ledger)_\w*\s*\(|update_(user|post)_meta\s*\([^)]*"
    r"(balance|wallet|ledger|supplier|cost)", re.I)


def classify(paths, diff_text=""):
    """Return (tier, reasons). Tier is 'high' or 'standard'."""
    reasons = []
    for p in paths:
        low = p.lower()
        if any(p == h or p.startswith(h) for h in HIGH_RISK_PATHS):
            reasons.append(f"high-path:{p}")
        elif any(w in low for w in HIGH_RISK_WORDS):
            reasons.append(f"high-path-word:{p}")
    if diff_text and HIGH_RISK_CONTENT.search(diff_text):
        reasons.append("high-content")
    return ("high" if reasons else "standard"), reasons


# --- Sensitive sources ------------------------------------------------
# Identifiers only (variable, array key, property, meta key, constant),
# never prose: a warning sentence naming ICCID is not a leak.
_SENSITIVE_NAME = (
    r"(?:wholesale\w*|supplier[_\-]?(?:cost|price|key|secret|token)"
    r"|cost[_\-]?price|buy[_\-]?price|raw[_\-]?cost|unit[_\-]?cost"
    r"|api[_\-]?key|secret[_\-]?key|access[_\-]?code|auth[_\-]?token"
    r"|activation[_\-]?(?:code|secret)|lpa(?:[_\-]?code|string)?"
    r"|iccid|qr[_\-]?(?:code|payload)|smdp\w*"
    r"|customer[_\-]?(?:email|phone|name|address)"
    r"|user[_\-]?(?:email|phone)|billing[_\-]?(?:email|phone|address)"
    r"|passport\w*|date[_\-]?of[_\-]?birth|personal[_\-]?data)"
)
SENSITIVE_IDENT = re.compile(
    r"(?:\$" + _SENSITIVE_NAME + r"\b"
    r"|\[\s*['\"]_?\w*" + _SENSITIVE_NAME + r"\w*['\"]\s*\]"
    r"|['\"]_?\w*" + _SENSITIVE_NAME + r"\w*['\"]\s*=>"
    r"|->\s*" + _SENSITIVE_NAME + r"\b"
    r"|\b(?:ESIMACCESS|SUPPLIER|PROVIDER)_\w*(?:KEY|SECRET|TOKEN)\b"
    r"|get_(?:post|user|order)_meta\s*\([^)]*['\"]_?\w*"
    + _SENSITIVE_NAME + r"\w*['\"])", re.I)

# --- Sinks -------------------------------------------------------------
SINKS = (
    ("public-response", re.compile(
        r"wp_send_json|rest_ensure_response|new\s+WP_REST_Response"
        r"|wp_ajax_|register_rest_route|json_encode\s*\(\s*\$|header\s*\("
        r"|\breturn\s+(?:array\s*\(|\[)", re.I)),
    ("language-model-tool", re.compile(
        r"tool[_\-]?(?:definition|schema|result|call)|function[_\-]?call"
        r"|chatbot|ask[_\-]?chilly|llm|openai|anthropic|gemini"
        r"|system[_\-]?prompt|tool_choice", re.I)),
    ("log", re.compile(
        r"error_log\s*\(|->\s*(?:log|info|warning|error|debug)\s*\("
        r"|wc_get_logger|file_put_contents\s*\([^)]*log", re.I)),
    ("screen", re.compile(
        r"\becho\b|\bprint\b|printf\s*\(|add_shortcode|<\?="
        r"|esc_html\s*\(|esc_attr\s*\(", re.I)),
)
# Path context upgrades a plain echo/return into a named sink.
PATH_SINKS = (
    ("language-model-tool", re.compile(r"chatbot|llm|tool|ask[-_]?chilly", re.I)),
    ("screen", re.compile(r"templates?/|patterns?/|dashboard|shortcode"
                          r"|partner|customer|account", re.I)),
    ("public-response", re.compile(r"rest|ajax|api|endpoint", re.I)),
)
# Values proven safe at the sink: boolean presence, hash, redaction,
# masking, counts. Anything else carrying taint fails.
SAFE_WRAPPER = re.compile(
    r"(?:''\s*!==|!==\s*''|empty\s*\(|isset\s*\(|hash\s*\(|hash_hmac\s*\("
    r"|redact\w*\s*\(|mask\w*\s*\(|count\s*\(|strlen\s*\(|boolval\s*\()", re.I)

ASSIGN = re.compile(r"(\$[A-Za-z_]\w*)\s*(?:\.=|=)\s*(.+?);?\s*$")
VAR = re.compile(r"\$[A-Za-z_]\w*")


def _strip_comment(line):
    s = line.strip()
    if s.startswith(("//", "#", "*", "/*")):
        return ""
    return line


def _sink_for(path, stmt):
    for name, pat in SINKS:
        if pat.search(stmt):
            # A bare return only counts in an API/tool/screen file;
            # a return in a pure domain class is not an exposure.
            if name == "public-response" and stmt.lstrip().startswith("return"):
                for pname, ppat in PATH_SINKS:
                    if ppat.search(path):
                        return pname
                continue
            return name
    for name, pat in PATH_SINKS:
        if pat.search(path) and re.search(r"\becho\b|return\s+(?:array|\[)", stmt):
            return name
    return None


def scan_text(path, text, added_lines=None):
    """Return leak hits [{path,line,sink,source}] for one file.

    Taint flows through assignments. When added_lines is given, only
    hits whose source or sink line was added are reported, so legacy
    code does not false-fail while new leaks still fail.
    """
    lines = text.splitlines()
    tainted = {}          # var -> (source line, label)
    hits = []
    # Join statements spanning lines (arrays sent to a sink).
    stmts, buf, start = [], [], 1
    for i, raw in enumerate(lines, 1):
        line = _strip_comment(raw)
        if not buf:
            start = i
        buf.append(line)
        joined = "\n".join(buf)
        if line.rstrip().endswith((";", "{", "}")) or i == len(lines):
            stmts.append((start, i, joined))
            buf = []
    for start, end, stmt in stmts:
        if not stmt.strip():
            continue
        m = ASSIGN.search(stmt.replace("\n", " "))
        sink = _sink_for(path, stmt)
        sensitive = SENSITIVE_IDENT.search(stmt)
        tainted_used = [v for v in VAR.findall(stmt) if v in tainted]
        # The assignment target itself is not a use.
        if m:
            tainted_used = [v for v in tainted_used if v != m.group(1)]
        if sink and (sensitive or tainted_used) and not SAFE_WRAPPER.search(stmt):
            src_line = start
            if tainted_used:
                src_line = tainted[tainted_used[0]][0]
            if added_lines is None or src_line in added_lines or \
                    any(n in added_lines for n in range(start, end + 1)):
                hits.append({"path": path, "line": start, "sink": sink,
                             "source_line": src_line})
            continue
        if m:
            target, rhs = m.group(1), m.group(2)
            if SENSITIVE_IDENT.search(rhs) or \
                    any(v in tainted for v in VAR.findall(rhs)):
                tainted[target] = (start, "tainted")
            elif target in tainted and not SAFE_WRAPPER.search(rhs):
                del tainted[target]  # reassigned to a clean value
    return hits


def check(paths, files, labels=(), added=None):
    """files: {path: text}. added: {path: set(line numbers)} or None.

    Returns (ok, tier, reasons, hits). High tier without the
    policy-approved label fails: that label is only applied after
    independent reviewer and security PASS on the exact head.
    """
    diff_text = "\n".join(files.values())
    tier, reasons = classify(paths, diff_text)
    hits = []
    for path, text in files.items():
        if path.startswith(("tests/", "stories/", "policy/")):
            continue  # fixtures/contracts name the fields, they do not leak
        hits.extend(scan_text(path, text,
                              (added or {}).get(path) if added else None))
    ok = not hits
    if tier == "high" and "policy-approved" not in labels:
        ok = False
        reasons.append("high-risk-without-policy-approved:"
                       "independent review and security PASS on exact "
                       "head required before auto-merge")
    return ok, tier, reasons, hits


def _git(*args):
    return subprocess.run(["git", *args], capture_output=True, text=True,
                          check=True).stdout


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument("--base", required=True)
    ap.add_argument("--head", required=True)
    ap.add_argument("--labels", default="")
    ap.add_argument("--secrecy-only", action="store_true",
                    help="deploy gate: scan leaks, skip label rule")
    a = ap.parse_args(argv)
    try:
        names = _git("diff", "--name-only", a.base, a.head).split()
        diff = _git("diff", "--unified=0", a.base, a.head)
    except subprocess.CalledProcessError as exc:
        print(f"money-secrecy-gate: FAIL unknown diff: {exc}")
        return 1
    added, current = {}, None
    for line in diff.splitlines():
        if line.startswith("+++ b/"):
            current = line[6:]
            added.setdefault(current, set())
        elif line.startswith("@@") and current:
            m = re.search(r"\+(\d+)(?:,(\d+))?", line)
            if m:
                first, count = int(m.group(1)), int(m.group(2) or 1)
                added[current].update(range(first, first + count))
    files = {}
    for name in names:
        p = Path(name)
        if p.is_file() and p.suffix in (".php", ".js", ".mjs", ".py",
                                        ".html", ".json", ".yml", ".yaml"):
            try:
                files[name] = p.read_text(errors="strict")
            except (OSError, UnicodeDecodeError) as exc:
                print(f"money-secrecy-gate: FAIL unreadable {name}: {exc}")
                return 1
    labels = () if a.secrecy_only else tuple(
        x for x in a.labels.split(",") if x)
    if a.secrecy_only:
        # Label rule does not apply after merge; leaks still fail.
        tier, reasons = classify(names, "\n".join(files.values()))
        hits = []
        for path, text in files.items():
            if path.startswith(("tests/", "stories/", "policy/")):
                continue
            hits.extend(scan_text(path, text, added.get(path)))
        ok = not hits
    else:
        ok, tier, reasons, hits = check(names, files, labels, added)
    print(f"money-secrecy-gate: tier={tier} reasons={reasons}")
    for h in hits:
        print(f"::error::sensitive value reaches {h['sink']} at "
              f"{h['path']}:{h['line']} (source line {h['source_line']})")
    print("money-secrecy-gate:", "PASS" if ok else "FAIL")
    return 0 if ok else 1


if __name__ == "__main__":
    sys.exit(main())
