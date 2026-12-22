#!/usr/bin/env python3
"""Story 78 (DEF-039): idle-line watchdog decision.

The hourly check reported idle for hours on 2026-12-22 while ready
work existed; reporting idle is not a watchdog. Pure decision only:
the caller (hourly lane) must act on the returned action in the
same run. Unknown state is never idle-and-fine and never PASS.
"""
import json, sys

def decide(open_prs, active_lane, ready_stories):
    """Return (action, reason). Counts may be None = unknown."""
    if open_prs is None or active_lane is None or ready_stories is None:
        return ("raise-defect", "watchdog state unknown; unknown never PASS")
    if active_lane or open_prs > 0:
        return ("report-progress", "lane active or pull request open")
    if ready_stories > 0:
        return ("start-next-lane", "idle line with ready work: start next story lane now, do not only report")
    return ("raise-defect", "idle line with no ready story picked: Pick failed, raise defect and pick next story")

def main(argv):
    data = json.loads(argv[1]) if len(argv) > 1 else {}
    action, reason = decide(data.get("open_prs"), data.get("active_lane"),
                            data.get("ready_stories"))
    print(json.dumps({"action": action, "reason": reason,
                      "ask": "is the line moving?", "check": data,
                      "decide": action, "save": "status record with ids",
                      "pick": action}))
    return 0 if action != "raise-defect" else 1

if __name__ == "__main__":
    raise SystemExit(main(sys.argv))
