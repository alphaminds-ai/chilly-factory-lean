#!/usr/bin/env python3
"""Metering: lead from measured timestamps only; tokens unknown unless metered."""
import json, pathlib, time
def lead_min(start, end):
    if end < start:
        raise ValueError("end before start")
    return round((end - start) / 60.0, 2)
def row(story, start, end, tokens=None, human_min=None, first_pass="unknown", rework=0, gate_catches=0, escapes=0):
    lead = lead_min(start, end)
    if tokens is not None and tokens < 0:
        raise ValueError("tokens cannot be negative")
    if human_min is not None and human_min < 0:
        raise ValueError("human_min cannot be negative")
    tok = tokens if tokens is not None else "unknown"
    hum = human_min if human_min is not None else "unknown"
    return f"{story},{lead},unknown,unknown,{tok},{hum},{first_pass},{rework},{gate_catches},{escapes}"

def record(path, story, phase, ts=None):
    """Persist wall-clock start/end timestamp for a story run."""
    if phase not in ("start", "end"):
        raise ValueError("phase must be start or end")
    p = pathlib.Path(path)
    data = json.loads(p.read_text()) if p.exists() else {}
    data.setdefault(story, {})[phase] = int(ts if ts is not None else time.time())
    p.write_text(json.dumps(data, indent=2))
    return data[story][phase]
