#!/usr/bin/env python3
"""Dead-letter remediation role: bounded, never silently auto-merges.

Classify dead-letter work, apply at most one bounded fix inside the
original story contract for validation failures, rerun local checks,
re-enter the synchronous pipeline on success, escalate to Sohail on
critical failure or second failure. Transient/rate-limited work
requeues with backoff, no fix attempted. Fresh reviewer and security
verdicts are still required after re-entry; auto_merge is always False.
"""
from __future__ import annotations
import re

def classify(case):
    text = str(case.get("error", "")).lower()
    if re.search(r"critical|secret|leak|security|escape|breach|credential|private key|auth bypass|exposed|disclosed|cve|exploitable|vulnerab|bypass|injection|privilege|escalation|xss|csrf|remote code|unauthorized", text):
        return "critical"
    if re.search(r"429|rate.?limit|quota|throttl", text):
        return "rate-limited"
    if re.search(r"timeout|timed out|connection|transient|503|502|unavailable", text):
        return "transient"
    return "validation"

def remediate(case, fixer=None, checker=None):
    kind = classify(case)
    try:
        if isinstance(case.get("attempts", 1), bool):
            raise ValueError
        attempts = int(case.get("attempts", 1))
    except (TypeError, ValueError):
        return {"classification": kind, "attempts": case.get("attempts"),
                "auto_merge": False, "requires_fresh_verdicts": True,
                "action": "escalate", "reason": "malformed-attempts"}
    base = {"classification": kind, "attempts": attempts,
            "auto_merge": False, "requires_fresh_verdicts": True}
    if kind == "critical" or attempts >= 2 or attempts < 1:
        return {**base, "action": "escalate",
                "reason": "critical" if kind == "critical" else "second-failure"}
    if kind in ("transient", "rate-limited"):
        return {**base, "action": "requeue", "backoff": True, "reason": kind}
    try:
        fixed = fixer is not None and fixer(case)
        checked = fixed and checker is not None and checker(case)
    except Exception:
        return {**base, "action": "escalate", "reason": "remediation-error"}
    if not fixed:
        return {**base, "action": "escalate", "reason": "no-bounded-fix"}
    if not checked:
        return {**base, "action": "escalate", "reason": "recheck-failed"}
    return {**base, "action": "reenter", "reason": "fix-verified-locally"}
