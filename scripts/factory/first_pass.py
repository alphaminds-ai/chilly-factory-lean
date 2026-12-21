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
    with open(path, "rb") as fh:
        data = fh.read(1024 * 1024 + 1)
    if len(data) > 1024 * 1024:
        raise ValueError("metrics file over 1 MiB cap")
    return list(csv.DictReader(data.decode().splitlines()))


def summarise(rows):
    yes = sum(1 for r in rows if r.get("first_pass") == "yes")
    no = sum(1 for r in rows if r.get("first_pass") == "no")
    unknown = len(rows) - yes - no
    rate = yes / (yes + no) if (yes + no) else None
    return {"yes": yes, "no": no, "unknown": unknown, "rate": rate}


def validate(rows, base=None, story_slugs=None, policy_approved=False):
    """Enum, unique, bound to story files, monotonic vs base.

    Class escapes eececf8: deleting a 'no' row, renaming it, or
    inventing a new 'yes' row all inflate the rate. So base stories
    must all survive, every row must name a real story file, and a
    newly added row starts unknown (outcome recorded in a later
    change, unknown -> known, never invented at insertion).
    """
    errors, seen = [], set()
    for r in rows:
        story = r.get("story", "")
        if story in seen:
            errors.append(f"duplicate metrics story {story}")
        seen.add(story)
        if r.get("first_pass") not in ("yes", "no", "unknown"):
            errors.append(f"{story}: first_pass must be yes|no|unknown")
    if story_slugs is not None:
        for r in rows:
            if r.get("story") not in story_slugs:
                errors.append(f"{r.get('story')}: no matching story file "
                              "(metrics row invented?)")
    if base is not None:
        before = {r.get("story"): r.get("first_pass") for r in base}
        added = [r for r in rows if r.get("story") not in before]
        for story in before:
            if story not in seen:
                # Slug correction to the real story file, same story
                # number + same outcome, policy-approved only.
                num = story.split("-")[1] if story.count("-") > 1 else None
                renamed = [r for r in added
                           if r.get("story", "").split("-")[1:2] == [num]
                           and r.get("first_pass") == before[story]]
                if not (policy_approved and renamed):
                    errors.append(f"{story}: metrics row deleted vs base "
                                  "(deletion/rename inflates first-pass)")
        for r in rows:
            old = before.get(r.get("story"))
            if old in ("yes", "no") and r.get("first_pass") != old:
                errors.append(f"{r.get('story')}: first_pass relabelled {old} -> {r.get('first_pass')}")
            if old is None and r.get("first_pass") in ("yes", "no"):
                num = r.get("story", "").split("-")[1:2]
                renamed = policy_approved and any(
                    b.split("-")[1:2] == num and b not in seen
                    and before[b] == r.get("first_pass") for b in before)
                if not renamed:
                    errors.append(f"{r.get('story')}: new row must start "
                                  "unknown, outcome recorded later")
    return errors


def meets(summary, min_rate):
    return summary["rate"] is not None and summary["rate"] >= min_rate


def main(argv=None):
    p = argparse.ArgumentParser()
    p.add_argument("metrics", nargs="?", default="metrics.csv")
    p.add_argument("--base", default=None, help="base metrics.csv for relabel guard")
    p.add_argument("--policy-approved", action="store_true")
    p.add_argument("--stories-dir", default=None,
                   help="bind rows to STORY-*.md slugs in this dir")
    p.add_argument("--min-rate", type=float, default=None,
                   help="blocking target 0..1; omit to report only")
    a = p.parse_args(argv)
    rows = load(pathlib.Path(a.metrics))
    slugs = None
    if a.stories_dir:
        slugs = {f.stem.lower() for f in pathlib.Path(a.stories_dir).glob("STORY-*.md")}
    errors = validate(rows, base=load(pathlib.Path(a.base)) if a.base else None,
                      story_slugs=slugs, policy_approved=a.policy_approved)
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
