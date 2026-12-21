#!/usr/bin/env python3
"""Story 26 metrics truth: recording/reporting only, never blocking.

Lead/tokens/human recorded where measured, else literal unknown.
First-pass computed from bound rows only (slug matches a story
file); unbound/invented rows listed, never counted. Totals sum
measured values only. Blocking enforcement parked (Sohail split).
"""
from __future__ import annotations
import argparse, csv, json, math, re, sys
from pathlib import Path
sys.path.insert(0, str(Path(__file__).parent))
import meter

HEADER = ("story,lead_min,active_min,wait_min,tokens,human_min,"
          "first_pass,rework_rounds,gate_catches,escapes")
FIELDS = ("lead_min", "tokens", "human_min")
# Slug is written raw into CSV: strict shape blocks comma/newline
# injection that could forge extra rows/columns. fullmatch (not
# match with $) so a trailing newline/CR cannot slip past: Python
# $ also matches just before a trailing newline.
SLUG_RE = re.compile(r"story-[0-9]+-[a-z0-9-]+")

def _num(v):
    try:
        n = float(str(v).strip())
    except (TypeError, ValueError):
        return None
    return n if math.isfinite(n) and n >= 0 else None

def _clean(n):
    return int(n) if float(n).is_integer() else round(n, 2)

def summarize(rows, bound_slugs):
    """rows: list of metrics.csv dicts, or None if source missing.
    bound_slugs: set of story slugs with a story file, or None."""
    if rows is None:
        return "unknown"
    bound = {str(s).lower() for s in bound_slugs} if bound_slugs else set()
    per, unbound = {}, []
    for r in rows:
        name = str(r.get("story") or "").strip()
        if name.lower() not in bound:
            unbound.append(name or "unknown"); continue
        per.setdefault(name.lower(), []).append(r)
    fp = {"yes": 0, "no": 0, "unknown": 0}
    agg = {k: {"measured": 0, "unknown": 0, "total": 0.0} for k in FIELDS}
    for name, dup in per.items():
        vals = {(str(r.get("first_pass") or "unknown").strip().lower())
                for r in dup}
        fp[vals.pop() if len(vals) == 1 and vals <= {"yes", "no"}
           else "unknown"] += 1
        for k in FIELDS:  # first row wins; duplicates never double-count
            n = _num(dup[0].get(k))
            if n is None:
                agg[k]["unknown"] += 1
            else:
                agg[k]["measured"] += 1; agg[k]["total"] += n
    for k in FIELDS:
        agg[k]["total"] = (_clean(agg[k]["total"])
                           if agg[k]["measured"] else "unknown")
    denom = fp["yes"] + fp["no"]
    fp["rate_known"] = round(fp["yes"] / denom, 3) if denom else "unknown"
    return {"mode": "report-only", "blocking": False,
            "rows": len(per), "unbound_rows": sorted(unbound),
            "duplicate_rows": sorted(n for n, d in per.items() if len(d) > 1),
            "first_pass": fp, **agg,
            "trace": ["metrics.csv bound rows (story file slug match)"]}

def record_row(path, story, start=None, end=None, tokens=None,
               human_min=None, first_pass="unknown", rework=0,
               gate_catches=0, escapes=0):
    """Append one story row; unmeasured stays unknown, never invented."""
    if not isinstance(story, str) or not SLUG_RE.fullmatch(story):
        raise ValueError(
            "story slug must match story-[0-9]+-[a-z0-9-]+")
    for label, v in (("rework", rework), ("gate_catches", gate_catches),
                     ("escapes", escapes)):
        # bool is an int subclass; str/float counts are not measured
        # counts. Reject all three, plus negatives, before any write.
        if isinstance(v, bool) or not isinstance(v, int) or v < 0:
            raise ValueError(f"{label} must be a non-negative int")
    if first_pass not in ("yes", "no", "unknown"):
        raise ValueError("first_pass must be yes/no/unknown")
    for label, v in (("tokens", tokens), ("human_min", human_min)):
        if v is not None and _num(v) is None:
            raise ValueError(f"{label} must be measured >= 0 or None")
    for label, v in (("start", start), ("end", end)):
        # bool is an int subclass; str/None-pair/nan/inf are not
        # measured timestamps. Reject before any write so lead_min
        # can never be recorded as nan/inf.
        if v is not None and (isinstance(v, bool)
                              or not isinstance(v, (int, float))
                              or not math.isfinite(v)):
            raise ValueError(f"{label} must be a finite timestamp or None")
    lead = (meter.lead_min(start, end)
            if start is not None and end is not None else "unknown")
    if lead != "unknown" and not math.isfinite(lead):
        raise ValueError("lead must be finite")
    p = Path(path)
    existing = p.read_text().splitlines() if p.exists() else []
    if any(ln.split(",", 1)[0].strip().lower() == story.lower()
           for ln in existing[1:]):
        raise ValueError(f"duplicate metrics row: {story}")
    row = (f"{story},{lead},unknown,unknown,"
           f"{_clean(tokens) if tokens is not None else 'unknown'},"
           f"{_clean(human_min) if human_min is not None else 'unknown'},"
           f"{first_pass},{rework},{gate_catches},{escapes}")
    with p.open("a") as fh:
        if not existing:
            fh.write(HEADER + "\n")
        fh.write(row + "\n")
    return row

def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--csv", default="metrics.csv")
    ap.add_argument("--stories", default="stories")
    a = ap.parse_args(argv)
    try:
        with open(a.csv) as fh:
            rows = list(csv.DictReader(fh))
    except Exception:
        rows = None
    bound = {p.stem.lower() for p in Path(a.stories).glob("STORY-*.md")}
    print(json.dumps({"metrics": summarize(rows, bound)}, indent=1))
    return 0  # report-only: bad/missing data never blocks (parked)

if __name__ == "__main__":
    sys.exit(main())
