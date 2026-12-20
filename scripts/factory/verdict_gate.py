#!/usr/bin/env python3
"""Independent verdict gate: fail closed on missing/stale/same-lane/FAIL."""
def check(verdicts, head, builder_lane, high=True):
    if not builder_lane:
        return False, "builder lane unknown"
    need = {"reviewer", "security"} if high else {"reviewer"}
    lanes = set()
    for v in verdicts:
        if v.get("head") != head:
            return False, f"stale head {v.get('role')}"
        if v.get("verdict") != "PASS":
            return False, f"{v.get('role')} not PASS"
        lane = v.get("lane", "")
        if not lane or lane == builder_lane:
            return False, f"{v.get('role')} lane not independent of builder"
        if lane in lanes:
            return False, "reviewer/security same lane"
        lanes.add(lane)
        need.discard(v.get("role"))
    if need:
        return False, f"missing verdicts {sorted(need)}"
    return True, "independent verdicts PASS exact head"
