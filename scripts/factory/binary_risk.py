#!/usr/bin/env python3
"""Binary risk routing, primary. Numeric scorer is shadow only.

High: protected paths, sensitive path keywords, or sensitive
patterns in diff. Standard: rest. Auto-approve is OFF regardless
of route (policy/risk-policy.yml).
"""
from __future__ import annotations
import re, sys

HIGH_PATHS = (".github/workflows/", "AGENTS.md", "scripts/factory/",
              "policy/", "bootstrap_factory.sh")
HIGH_PATH_WORDS = ("payment", "supplier", "pricing", "checkout",
                   "provisioning", "provider", "wallet", "credential")
HIGH_PATTERNS = [r"add_(action|filter)\s*\(", r"register_rest_route",
                 r"wp_ajax_", r"\$wpdb->", r"update_option|add_option|delete_option",
                 r"update_user_meta|update_post_meta", r"current_user_can",
                 r"wp_verify_nonce|check_admin_referer",
                 r"payment|checkout|wallet|provisioning|credential|secret"
                 r"|supplier|pricing|provider",
                 r"->\s*(charges|orders)\s*->\s*create\s*\(",
                 r"\bprovision\w*\s*\(", r"create_?order\s*\(",
                 r"calculat\w*price|price\w*calculat",
                 r"\beval\s*\(", r"->\s*query\s*\(|mysqli_query\s*\(",
                 r"\byaml\s*\.\s*(?:load|unsafe_load)\s*\(|from\s+yaml\s+import[\s\S]*?\b(?:load|unsafe_load)\b|from\s+yaml\s+import\s+\*|import\s+yaml\s+as\s+\w+"
                 r"|\bunserialize\s*\(|\bshell_exec\s*\(",
                 r"new\s+PDO\s*\("]

def route(paths, diff=""):
    reasons = []
    for p in paths:
        low = p.lower()
        if any(p == h or p.startswith(h) for h in HIGH_PATHS):
            reasons.append(f"high-path:{p}")
        elif any(w in low for w in HIGH_PATH_WORDS):
            reasons.append(f"high-path-word:{p}")
    for pat in HIGH_PATTERNS:
        if re.search(pat, diff, re.I):
            reasons.append(f"high-pattern:{pat}")
    return ("high" if reasons else "standard"), reasons

if __name__ == "__main__":
    paths = sys.argv[1:]
    diff = sys.stdin.read() if not sys.stdin.isatty() else ""
    r, reasons = route(paths, diff)
    print(r); [print(x) for x in reasons]
