#!/usr/bin/env python3
"""Policy-as-code gate: defect register mapping must be complete.

Story 23 hardening: unique DEF ids, clause long enough to be a real
contract clause, regression test file must exist, marker present,
register versioned with its rule. Every defect closed in future must
land here with clause -> test -> marker in the same cycle, or CI fails.
"""
import ast
import json
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]
ID_RE = re.compile(r"^DEF-\d+$")


def check(reg, root, base=None, policy_approved=False):
    """Return errors; empty means register complete and consistent."""
    errors = []
    if not isinstance(reg.get("version"), int) or isinstance(reg.get("version"), bool) or reg["version"] < 1:
        errors.append("register version missing or < 1")
    if len(str(reg.get("rule", "")).strip()) < 20:
        errors.append("register rule missing or too short")
    defects = reg.get("defects") or []
    if not defects:
        errors.append("empty defect register")
    seen = set()
    for d in defects:
        did = str(d.get("id", "?"))
        if not ID_RE.match(did):
            errors.append(f"{did}: id must match DEF-<number>")
        if did in seen:
            errors.append(f"{did}: duplicate defect id")
        seen.add(did)
        for k in ("name", "clause", "test", "marker"):
            if not str(d.get(k, "")).strip():
                errors.append(f"{did} missing {k}")
        if 0 < len(str(d.get("clause", "")).strip()) < 20:
            errors.append(f"{did} clause too short to be a contract clause")
        test = str(d.get("test", ""))
        test_path = (pathlib.Path(root) / test).resolve() if test else None
        tests_dir = (pathlib.Path(root) / "tests").resolve()
        if test and tests_dir not in test_path.parents:
            errors.append(f"{did} test escapes tests/ after resolving: {test}")
        elif test and not test_path.is_file():
            errors.append(f"{did} test missing {test}")
        marker = str(d.get("marker", ""))
        if marker and test_path is not None and test_path.is_file():
            if not _marker_live(marker, test_path):
                errors.append(f"{did} marker not live in named test "
                              f"{test} (AST: test name or used string, "
                              f"never comment/docstring/dead string): {marker}")
    if base is not None:
        # Content monotonicity: keeping IDs while gutting clause/rule/
        # test/marker is shrink by another name (class escape eececf8).
        if str(base.get("rule", "")) not in str(reg.get("rule", "")):
            errors.append("register rule gutted vs base (must contain base rule)")
        if _negated(str(base.get("rule", "")), str(reg.get("rule", "")), policy_approved):
            errors.append("register rule negation/prepend vs base")
        if isinstance(reg.get("version"), int) and isinstance(base.get("version"), int):
            if reg["version"] < base["version"]:
                errors.append("register version went backwards vs base")
        now = {str(d.get("id")): d for d in defects}
        for bd in base.get("defects") or []:
            bid = str(bd.get("id"))
            nd = now.get(bid)
            if nd is None:
                errors.append(f"defect register shrank vs base, missing {bid}")
                continue
            if str(bd.get("clause", "")) not in str(nd.get("clause", "")):
                errors.append(f"{bid} clause gutted vs base")
            if _negated(str(bd.get("clause", "")), str(nd.get("clause", "")), policy_approved):
                errors.append(f"{bid} clause negation/prepend vs base")
            for k in ("name", "test", "marker"):
                if str(nd.get(k, "")) != str(bd.get(k, "")) and not policy_approved:
                    errors.append(f"{bid} {k} changed vs base without "
                                  f"policy-approved ({bd.get(k)!r} -> {nd.get(k)!r})")
    return errors



def _marker_live(marker, test_path):
    """Marker must sit inside a real executing assertion.

    Counts: string constant inside an assert statement or assert*
    call; constant in a for-loop iterable whose body asserts; test
    function/class name whose body contains assertions. Comments,
    docstrings, dead/bare/print strings and empty tests never count
    (reviewer 7902510865, 7902654059).
    """
    try:
        tree = ast.parse(test_path.read_text(errors="ignore"))
    except SyntaxError:
        return False

    def has_assert(node):
        return any(isinstance(n, ast.Assert) or
                   (isinstance(n, ast.Call) and
                    ((isinstance(n.func, ast.Attribute)
                      and n.func.attr.startswith("assert")) or
                     (isinstance(n.func, ast.Name)
                      and n.func.id.startswith("assert"))))
                   for n in ast.walk(node))

    for node in ast.walk(tree):
        if isinstance(node, (ast.FunctionDef, ast.AsyncFunctionDef,
                             ast.ClassDef)):
            if marker in node.name and has_assert(node):
                return True
        if isinstance(node, ast.Assert):
            if any(isinstance(n, ast.Constant) and isinstance(n.value, str)
                   and marker in n.value for n in ast.walk(node)):
                return True
        if isinstance(node, ast.Call):
            fname = (node.func.attr if isinstance(node.func, ast.Attribute)
                     else node.func.id if isinstance(node.func, ast.Name)
                     else "")
            if fname.startswith("assert") and any(
                    isinstance(n, ast.Constant) and isinstance(n.value, str)
                    and marker in n.value for n in ast.walk(node)):
                return True
        if isinstance(node, ast.For) and has_assert(node):
            if any(isinstance(n, ast.Constant) and isinstance(n.value, str)
                   and marker in n.value for n in ast.walk(node.iter)):
                return True
    return False


def _negated(base_text, new_text, policy_approved=False):
    """Exact base, or append-only suffix with policy-approved.

    Any suffix (advisory/doesn't apply/only on Tuesdays) without
    policy approval fails; prepend always fails (7902654059).
    """
    if new_text == base_text:
        return False
    if not new_text.startswith(base_text):
        return True
    return not policy_approved


def main():
    reg = json.loads((ROOT / "policy/defects.json").read_text())
    base, args = None, sys.argv[1:]
    policy_approved = "--policy-approved" in args
    if "--base" in args:
        base = json.loads(pathlib.Path(args[args.index("--base") + 1]).read_text())
    errors = check(reg, ROOT, base=base, policy_approved=policy_approved)
    for e in errors:
        print(f"policy gate FAIL: {e}")
    if errors:
        return 1
    print(f"policy gate PASS: {len(reg['defects'])} defects mapped clause->test->marker")
    return 0


if __name__ == "__main__":
    sys.exit(main())
