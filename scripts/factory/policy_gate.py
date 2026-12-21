#!/usr/bin/env python3
"""Policy-as-code gate: defect register mapping must be complete."""
import json, pathlib, sys
ROOT = pathlib.Path(__file__).resolve().parents[2]
def main():
    reg = json.loads((ROOT / "policy/defects.json").read_text())
    defects = reg.get("defects") or []
    if not defects:
        print("policy gate FAIL: empty defect register"); return 1
    for d in defects:
        for k in ("id", "name", "clause", "test", "marker"):
            if not str(d.get(k, "")).strip():
                print(f"policy gate FAIL: {d.get('id','?')} missing {k}"); return 1
        if not (ROOT / d["test"]).exists():
            print(f"policy gate FAIL: {d['id']} test missing {d['test']}"); return 1
    print(f"policy gate PASS: {len(defects)} defects mapped clause->test->marker")
    return 0
if __name__ == "__main__":
    sys.exit(main())
