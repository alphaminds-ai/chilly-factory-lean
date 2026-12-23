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
    r"|\b(wallet|ledger|refund|payout|pay_out|process_refund|supplier|provision)\w*\s*\("
    r"|update_(user|post)_meta\s*\([^)]*"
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
    r"|(?:->|\.)\s*" + _SENSITIVE_NAME + r"\b"
    r"|\b(?:ESIMACCESS|SUPPLIER|PROVIDER)_\w*(?:KEY|SECRET|TOKEN)\b"
    r"|(?:->|\.)\s*(?:email|phone)\b|\[\s*['\"]cost['\"]\s*\]"
    r"|get_(?:post|user|order)_meta\s*\([^)]*['\"]_?\w*"
    + _SENSITIVE_NAME + r"\w*['\"])", re.I)

# --- Sinks -------------------------------------------------------------
SINKS = (
    ("public-response", re.compile(
        r"wp_send_json|rest_ensure_response|new\s+WP_REST_Response"
        r"|wp_ajax_|register_rest_route|json_encode\s*\(\s*\$|header\s*\("
        r"|\breturn\s+(?:array\s*\(|\[|\$)", re.I)),
    ("language-model-tool", re.compile(
        r"tool[_\-]?(?:definition|schema|result|call)|function[_\-]?call"
        r"|chat/completions|openai|anthropic|gemini"
        r"|system[_\-]?prompt|tool_choice", re.I)),
    ("log", re.compile(
        r"error_log\s*\(|->\s*(?:log|info|warning|error|debug)\s*\("
        r"|wc_get_logger|file_put_contents\s*\(|var_dump\s*\(|print_r\s*\("
        r"|\bdie\s*\(|\bexit\s*\(|throw\s+new|wp_mail\s*\(|setcookie\s*\("
        r"|update_option\s*\(|set_transient\s*\(|wp_remote_(?:post|get|request)\s*\("
        r"|curl_exec\s*\(|console\.(?:log|error)\s*\(|innerHTML|document\.write"
        r"|fetch\s*\(", re.I)),
    ("screen", re.compile(
        r"\becho\b|\bprint\b|printf\s*\(|add_shortcode|<\?="
        r"|esc_html\s*\(|esc_attr\s*\(", re.I)),
)
# Path context upgrades a plain echo/return into a named sink.
PATH_SINKS = (
    ("screen", re.compile(r"templates?/|patterns?/|dashboard|shortcode"
                          r"|partner|customer|account", re.I)),
    ("public-response", re.compile(r"rest|ajax|api|endpoint", re.I)),
)
# Values proven safe at the sink: boolean presence, hash, redaction,
# masking, counts. Anything else carrying taint fails.
SAFE_WRAPPER = re.compile(
    r"(?:''\s*!==|!==\s*''|empty\s*\(|isset\s*\(|hash\s*\(|hash_hmac\s*\("
    r"|redact\w*\s*\(|mask\w*\s*\(|count\s*\(|strlen\s*\(|boolval\s*\()", re.I)

ASSIGN = re.compile(r"(\$[A-Za-z_]\w*)\s*(?:\.=|(?<![=!<>])=(?![=>]))\s*(.+?);?\s*$")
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
        if pat.search(path) and re.search(r"\becho\b|return\s+(?:array|\[|\$)", stmt):
            return name
    return None



SAFE_CALL = re.compile(
    r"(?:hash|hash_hmac|redact\w*|mask\w*|count|strlen|boolval|empty|isset"
    r"|get_the_title|get_the_id|intval|absint)"
    r"\s*\((?:[^()]|\([^()]*\))*\)", re.I)
SAFE_CMP = re.compile(
    r"(?:''\s*!==\s*\$\w+|\$\w+\s*!==\s*''|''\s*===\s*\$\w+"
    r"|\$\w+\s*===\s*'')")
WHOLE_PAYLOAD = re.compile(
    r"\$(?:current_user|wc_order|selected_(?:supplier|provider|plan|order|user|customer|product)s?(?:_(?:data|details|response|payload|profile))?|"
    r"(?:supplier|provider|plan|order|user|customer|product)s?"
    r"(?:_(?:data|details|response|payload|profile|rows?|result|info))?"
    r"|\w+_(?:supplier|provider|plan|order|user|customer|product)s?"
    r"(?:_(?:data|details|response|payload|profile))?)"
    r"(?!\s*(?:\[|->|\.))\b"
    r"|get_(?:post|user|order)_meta\s*\((?:[^(),]|\([^()]*\))*\)", re.I)
DYNAMIC = re.compile(
    r"(?:\$\w+\s*\(|call_user_func|base64_decode\s*\([^)]*['\"]"
    r"|['\"]\w+['\"]\s*\.\s*['\"]\w+['\"]\s*=>)", re.I)


def _strip_safe(stmt):
    """Remove only the safe-wrapped operands, keep the rest visible."""
    # Mask quoted strings: single-quoted text is inert; double-quoted
    # interpolation still exposes its variables as raw values.
    def _dq(m):
        seg = m.group(0)
        if "$" not in seg and SENSITIVE_IDENT.search("[" + seg + "]"):
            return seg
        exprs = re.findall(
            r"\$\{?\w+\}?(?:\[[^\]]*\]|->\w+)*", seg)
        exprs = [e.replace("${", "$").replace("}", "") for e in exprs]
        return " " + " ".join(exprs) + " "
    out = re.sub(r'"(?:[^"\\]|\\.)*"', _dq, stmt)
    out = re.sub(r"'(?:[^'\\]|\\.)*'",
                 lambda m: m.group(0) if SENSITIVE_IDENT.search(
                     "[" + m.group(0) + "]") else "'SAFE'", out)
    out = SAFE_CMP.sub("SAFE", out)
    atom = (r"(?:\$\w+(?:\[[^\]]*\]|->\w+(?:\([^()]*\))?)*"
            r"|\w+(?:::\w+)?(?:\([^()]*\))?|\d+(?:\.\d+)?"
            r"|null|true|false|'SAFE'|[-+]?(?:\d+(?:\.\d+)?|\.\d+)"
            r"|\((?:[^()]|\([^()]*\))*\))")
    operand = atom + r"(?:\s*[-+*/%]\s*" + atom + r")*"
    out = re.sub(operand + r"\s*(?:===|!==|==|!=|<=|>=|<|>)\s*"
                 + operand, "SAFE", out)
    prev = None
    while prev != out:
        prev = out
        out = SAFE_CALL.sub("SAFE", out)
    return out


def scan_text(path, text, added_lines=None, initial_taint=None):
    """Return leak hits [{path,line,sink,source}] for one file.

    Taint flows through assignments. When added_lines is given, only
    hits whose source or sink line was added are reported, so legacy
    code does not false-fail while new leaks still fail.
    """
    lines = text.splitlines()
    tainted = dict(initial_taint or {})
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
        stripped = _strip_safe(stmt)
        sensitive = SENSITIVE_IDENT.search(stripped)
        tainted_used = [v for v in VAR.findall(stripped) if v in tainted]
        if m:
            tainted_used = [v for v in tainted_used if v != m.group(1)]
        whole = bool(WHOLE_PAYLOAD.search(stripped)) and sink in (
            "public-response", "language-model-tool", "log", "screen")
        dynamic = bool(DYNAMIC.search(stmt)) and bool(
            SENSITIVE_IDENT.search(stmt) or tainted_used)
        if sink and (sensitive or tainted_used or whole or dynamic):
            src_line = start
            if tainted_used:
                src_line = tainted[tainted_used[0]][0]
            if added_lines is None or src_line in added_lines or \
                    any(n in added_lines for n in range(start, end + 1)):
                hits.append({"path": path, "line": start, "sink": sink,
                             "source_line": src_line})
            continue
        flat = stmt.replace("\n", " ")
        fe = re.search(r"foreach\s*\(\s*(\$\w+)[^)]*?as\s+"
                       r"(?:\$\w+\s*=>\s*)?(\$\w+)", flat)
        if fe and (fe.group(1) in tainted or SENSITIVE_IDENT.search(flat)):
            tainted[fe.group(2)] = (start, "tainted")
        li = re.search(r"list\s*\(([^)]*)\)\s*=\s*(.+)", flat)
        if li and (SENSITIVE_IDENT.search(li.group(2)) or
                   any(v in tainted for v in VAR.findall(li.group(2)))):
            for v in VAR.findall(li.group(1)):
                tainted[v] = (start, "tainted")
        if m:
            target, rhs = m.group(1), m.group(2)
            rhs_clean = _strip_safe(rhs)
            if SENSITIVE_IDENT.search(rhs_clean) or \
                    WHOLE_PAYLOAD.search(rhs_clean) or \
                    any(v in tainted for v in VAR.findall(rhs_clean)):
                tainted[target] = (start, "tainted")
            elif target in tainted:
                del tainted[target]  # reassigned clean / wholly wrapped
        # Container / property / superglobal writes taint the container.
        cm = re.search(r"(\$\w+)(?:\[[^\]]*\]|->\w+)+\s*(?:\.=|(?<![=!<>])=(?![=>]))\s*(.+)",
                       flat)
        if cm and (SENSITIVE_IDENT.search(_strip_safe(cm.group(2))) or
                   WHOLE_PAYLOAD.search(_strip_safe(cm.group(2))) or
                   any(v in tainted
                       for v in VAR.findall(_strip_safe(cm.group(2))))):
            tainted[cm.group(1)] = (start, "tainted")
        # JS: const x = plan.wholesale_cost / fetch payload
        jm = re.search(r"(?:const|let|var)\s+(\w+)\s*=\s*(.+)", flat)
        if jm and SENSITIVE_IDENT.search(jm.group(2).replace(".", "->")):
            tainted["$" + jm.group(1)] = (start, "tainted")
        if sink and any(("$" + v) in tainted
                        for v in re.findall(r"\b(\w+)\b", stripped)):
            if added_lines is None or any(
                    n in added_lines for n in range(start, end + 1)):
                if not any(h["line"] == start for h in hits):
                    hits.append({"path": path, "line": start, "sink": sink,
                                 "source_line": start})
    return hits



def _cross_file_seed(files):
    """Fixpoint taint seed across changed files, any file order."""
    seed = {}
    texts = [t for pth, t in files.items()
             if not pth.startswith(("tests/", "stories/"))]
    for text in texts:
        for v in VAR.findall(text):
            if SENSITIVE_IDENT.search(v):
                seed[v] = (1, "tainted")
    changed = True
    while changed:
        changed = False
        for text in texts:
            stmts, buf = [], []
            for raw in text.splitlines():
                buf.append(raw.strip())
                if raw.rstrip().endswith((";", "{", "}")):
                    stmts.append(" ".join(buf)); buf = []
            if buf:
                stmts.append(" ".join(buf))
            for flat in stmts:
                targets, rhs = [], ""
                m = ASSIGN.search(flat)
                cm = re.search(r"(\$\w+)(?:\[[^\]]*\]|->\w+)+\s*(?:\.=|(?<![=!<>])=(?![=>]))\s*(.+)", flat)
                li = re.search(r"list\s*\(([^)]*)\)\s*=\s*(.+)", flat)
                fe = re.search(r"foreach\s*\(\s*(\$\w+)[^)]*?as\s+"
                               r"(?:\$\w+\s*=>\s*)?(\$\w+)", flat)
                if fe:
                    targets, rhs = [fe.group(2)], fe.group(1)
                elif li:
                    targets, rhs = VAR.findall(li.group(1)), li.group(2)
                elif cm:
                    targets, rhs = [cm.group(1)], cm.group(2)
                elif m:
                    targets, rhs = [m.group(1)], m.group(2)
                clean = _strip_safe(rhs)
                if targets and (SENSITIVE_IDENT.search(clean) or
                                WHOLE_PAYLOAD.search(clean) or
                                any(v in seed for v in VAR.findall(clean))):
                    for t in targets:
                        if t not in seed:
                            seed[t] = (1, "tainted"); changed = True
    return seed

def check(paths, files, labels=(), added=None):
    """files: {path: text}. added: {path: set(line numbers)} or None.

    Returns (ok, tier, reasons, hits). High tier without the
    policy-approved label fails: that label is only applied after
    independent reviewer and security PASS on the exact head.
    """
    diff_text = "\n".join(files.values())
    tier, reasons = classify(paths, diff_text)
    hits = []
    seed = _cross_file_seed(files)
    for path, text in files.items():
        if path.startswith(("tests/", "stories/")):
            continue  # fixtures/contracts name the fields, they do not leak
        hits.extend(scan_text(path, text,
                              (added or {}).get(path) if added else None,
                              initial_taint=seed))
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
    ap.add_argument("--full-tree", action="store_true",
                    help="scan whole deployable tree, not only diff")
    a = ap.parse_args(argv)
    try:
        names = [n for n in _git("diff", "--name-only", "-z",
                                 a.base, a.head).split("\0") if n]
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
    if a.full_tree:
        roots = [Path("wp-content/plugins"), Path("wp-content/themes")]
        names = sorted(str(p) for r in roots if r.exists()
                       for p in r.rglob("*") if p.is_file()
                       and "tests" not in p.parts)
        added = {}
    files = {}
    for name in names:
        p = Path(name)
        if not p.exists():
            continue  # deleted in this change
        if not p.is_file():
            print(f"money-secrecy-gate: FAIL unscannable {name}")
            return 1
        if p.suffix.lower() in (".png", ".jpg", ".jpeg", ".webp", ".gif",
                                ".ico", ".woff", ".woff2", ".zip"):
            continue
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
        seed = _cross_file_seed(files)
        for path, text in files.items():
            if path.startswith(("tests/", "stories/")):
                continue
            hits.extend(scan_text(path, text,
                                  None if a.full_tree else added.get(path),
                                  initial_taint=seed))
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
