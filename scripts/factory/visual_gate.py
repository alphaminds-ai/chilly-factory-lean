#!/usr/bin/env python3
"""Independent visual gate: computed styles vs approved baseline.
Unknown/missing view or field = FAIL, never PASS."""
import json, sys
def compare(base, actual):
    errs=[]
    for view, want in base.get("views",{}).items():
        got = actual.get(view)
        if not isinstance(got, dict):
            errs.append(f"{view}: missing"); continue
        for k,v in want.items():
            if got.get(k)!=v: errs.append(f"{view}.{k}={got.get(k)!r} want {v!r}")
        c=base.get("common",{})
        if got.get("searchBtnBg")!=c.get("searchBtnBg"): errs.append(f"{view}.searchBtnBg={got.get('searchBtnBg')!r}")
        if got.get("toggle") is not True: errs.append(f"{view}.toggle missing")
        if (got.get("cardRadius") or 0) < c.get("minCardRadius",0): errs.append(f"{view}.cardRadius {got.get('cardRadius')}")
        if (got.get("wrapRadius") or 0) < c.get("minWrapRadius",0): errs.append(f"{view}.wrapRadius {got.get('wrapRadius')}")
        if c.get("heroBgContains","") not in (got.get("heroBg") or ""): errs.append(f"{view}.heroBg {got.get('heroBg')!r}")
    return errs
if __name__=="__main__":
    base=json.load(open(sys.argv[1])); actual=json.load(open(sys.argv[2]))
    errs=compare(base,actual)
    if errs:
        print("VISUAL GATE FAIL"); [print(" -",e) for e in errs]; sys.exit(1)
    print("VISUAL GATE PASS", len(actual), "views vs baseline v"+str(base["version"]))
