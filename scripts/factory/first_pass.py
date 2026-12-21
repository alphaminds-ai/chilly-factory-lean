#!/usr/bin/env python3
"""First-pass measurement (Story 23).

Rate = yes / (yes + no) from metrics.csv. Unknown rows are reported,
never counted as pass or fail. No known rows -> rate unknown -> any
target check fails closed. Target is a measurement gate, not a
claim: CI reports it every run; --min-rate makes it blocking only
when Sohail sets the target.
"""
import argparse
import csv
import pathlib
import sys


def load(path):
    with open(path, newline="") as fh:
        return list(csv.DictReader(fh))


def summarise(rows):
    yes = sum(1 for r in rows if r.get("first_pass") == "yes")
    no = sum(1 for r in rows if r.get("first_pass") == "no")
    unknown = len(rows) - yes - no
    rate = yes / (yes + no) if (yes + no) else None
    return {"yes": yes, "no": no, "unknown": unknown, "rate": rate}


def validate(rows, base=None):
    """Enum, unique story, no relabelling known first-pass to unknown."""
    errors, seen = [], set()
    for r in rows:
        story = r.get("story", "")
        if story in seen:
            errors.append(f"duplicate metrics story {story}")
        seen.add(story)
        if r.get("first_pass") not in ("yes", "no", "unknown"):
            errors.append(f"{story}: first_pass must be yes|no|unknown")
    if base is not None:
        before = {r.get("story"): r.get("first_pass") for r in base}
        for r in rows:
            old = before.get(r.get("story"))
            if old in ("yes", "no") and r.get("first_pass") != old:
                errors.append(f"{r.get('story')}: first_pass relabelled {old} -> {r.get('first_pass')}")
    return errors


def meets(summary, min_rate):
    return summary["rate"] is not None and summary["rate"] >= min_rate


def main(argv=None):
    p = argparse.ArgumentParser()
    p.add_argument("metrics", nargs="?", default="metrics.csv")
    p.add_argument("--base", default=None, help="base metrics.csv for relabel guard")
    p.add_argument("--min-rate", type=float, default=None,
                   help="blocking target 0..1; omit to report only")
    a = p.parse_args(argv)
    rows = load(pathlib.Path(a.metrics))
    errors = validate(rows, base=load(pathlib.Path(a.base)) if a.base else None)
    for e in errors:
        print(f"first-pass FAIL: {e}")
    if errors:
        return 1
    s = summarise(rows)
    rate = "unknown" if s["rate"] is None else f"{s['rate']:.1%}"
    print(f"first-pass: {rate} (yes={s['yes']} no={s['no']} "
          f"unknown={s['unknown']}, unknown never counted)")
    if a.min_rate is not None and not meets(s, a.min_rate):
        print(f"first-pass FAIL: below target {a.min_rate:.1%}")
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
