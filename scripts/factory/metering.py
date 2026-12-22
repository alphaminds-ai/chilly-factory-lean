#!/usr/bin/env python3
"""Story 93 metering truth from GitHub timestamps, offline only.

Input is a JSON file holding a list of records exported with the
GitHub command line, one per story:
  story, issue_created_at (or null), pr_created_at, merged_at,
  verdicts: list of objects with verdict PASS or FAIL and head.
Lead time is issue to merge when an issue exists, else pull
request to merge, and the basis is named in every row. First pass
means no FAIL verdict. Rework rounds count distinct heads that
received a FAIL verdict. Gate catches count FAIL verdicts.
Tokens and human minutes are unknown: GitHub carries neither,
and unknown is never invented. No network call is made here.
"""
import json
import sys
from datetime import datetime, timezone


def _parse(ts):
    if not ts:
        return None
    return datetime.fromisoformat(str(ts).replace("Z", "+00:00"))


def row(record):
    merged = _parse(record.get("merged_at"))
    issue = _parse(record.get("issue_created_at"))
    pr = _parse(record.get("pr_created_at"))
    start, basis = (issue, "issue-to-merge") if issue else (pr, "pr-to-merge")
    if merged is None or start is None:
        lead = "unknown"
    else:
        if merged < start:
            raise ValueError("merged before start for " + str(record.get("story")))
        lead = round((merged - start).total_seconds() / 60.0, 2)
    verdicts = record.get("verdicts") or []
    fails = [v for v in verdicts if str(v.get("verdict", "")).upper() == "FAIL"]
    return {
        "story": record.get("story"),
        "lead_min": lead,
        "lead_basis": basis if lead != "unknown" else "unknown",
        "active_min": "unknown",
        "wait_min": "unknown",
        "tokens": "unknown",
        "human_min": "unknown",
        "first_pass": "no" if fails else "yes",
        "rework_rounds": len({v.get("head") for v in fails}),
        "gate_catches": len(fails),
        "escapes": "unknown",
    }


def rows(records):
    return [row(r) for r in records]


def csv_line(r):
    fields = ("story", "lead_min", "active_min", "wait_min", "tokens",
              "human_min", "first_pass", "rework_rounds", "gate_catches",
              "escapes")
    return ",".join(str(r[f]) for f in fields)


def main(argv=None):
    argv = sys.argv[1:] if argv is None else argv
    if len(argv) != 1:
        print("usage: metering.py github-export.json", file=sys.stderr)
        return 2
    with open(argv[0], encoding="utf-8") as fh:
        records = json.load(fh)
    for r in rows(records):
        print(csv_line(r) + "  # lead basis " + r["lead_basis"])
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
