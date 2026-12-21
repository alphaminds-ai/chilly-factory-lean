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
    """Marker inside a live assertion in an unskipped test function.

    Class-complete pruning (reviewer/security 48e0208): constant
    falsy/truthy branches, empty loops, nested scopes, class/bare/
    in-body skips, after return/raise/break/continue, tautological
    and message-only asserts never count.
    """
    try:
        tree = ast.parse(test_path.read_text(errors="ignore"))
    except SyntaxError:
        return False

    def const_eval(node):
        if isinstance(node, ast.Constant):
            return True, node.value
        if isinstance(node, ast.UnaryOp) and isinstance(node.op, ast.Not):
            ok, val = const_eval(node.operand)
            return (True, not val) if ok else (False, None)
        if isinstance(node, ast.BoolOp):
            vals = [const_eval(v) for v in node.values]
            if all(ok for ok, _ in vals):
                return True, (all(v for _, v in vals)
                              if isinstance(node.op, ast.And)
                              else any(v for _, v in vals))
        return False, None

    def is_skip_call(node):
        if not isinstance(node, ast.Expr) or not isinstance(node.value, ast.Call):
            return False
        f = node.value.func
        name = (f.attr if isinstance(f, ast.Attribute)
                else f.id if isinstance(f, ast.Name) else "")
        return name in ("skipTest", "skip", "skipIf", "skipUnless")

    def live_nodes(node, root=True):
        if not root and isinstance(node, (ast.FunctionDef,
                                          ast.AsyncFunctionDef, ast.ClassDef,
                                          ast.Lambda)):
            return
        if isinstance(node, (ast.If, ast.While)):
            yield node
            ok, val = const_eval(node.test)
            if ok and not val:
                blocks = [node.orelse]
            elif ok and val:
                blocks = [node.body] + ([] if isinstance(node, ast.While)
                                        else [node.orelse][:0])
            else:
                blocks = [node.body, node.orelse]
            for block in blocks:
                for stmt in block:
                    yield from live_nodes(stmt, root=False)
                    if isinstance(stmt, (ast.Return, ast.Raise, ast.Break,
                                         ast.Continue)) or is_skip_call(stmt):
                        break
            return
        if isinstance(node, ast.For):
            yield node
            empty = (isinstance(node.iter, (ast.List, ast.Tuple, ast.Set))
                     and not node.iter.elts)
            for block in ([node.orelse] if empty else [node.body, node.orelse]):
                for stmt in block:
                    yield from live_nodes(stmt, root=False)
                    if isinstance(stmt, (ast.Return, ast.Raise, ast.Break,
                                         ast.Continue)) or is_skip_call(stmt):
                        break
            yield from live_nodes(node.iter, root=False)
            return
        yield node
        for field in ("body", "orelse", "finalbody"):
            block = getattr(node, field, None)
            if isinstance(block, list) and block and isinstance(block[0], ast.stmt):
                for stmt in block:
                    yield from live_nodes(stmt, root=False)
                    if isinstance(stmt, (ast.Return, ast.Raise, ast.Break,
                                         ast.Continue)) or is_skip_call(stmt):
                        break
        for child in ast.iter_child_nodes(node):
            if not isinstance(child, ast.stmt):
                yield from live_nodes(child, root=False)

    def skipped(node):
        for dec in getattr(node, "decorator_list", []):
            target = dec.func if isinstance(dec, ast.Call) else dec
            name = (target.attr if isinstance(target, ast.Attribute)
                    else target.id if isinstance(target, ast.Name) else "")
            if "skip" in name.lower() or name == "expectedFailure":
                return True
        return False

    def marker_const(node):
        return any(isinstance(n, ast.Constant) and isinstance(n.value, str)
                   and marker in n.value for n in ast.walk(node))

    def assert_call_live(node):
        fname = (node.func.attr if isinstance(node.func, ast.Attribute)
                 else node.func.id if isinstance(node.func, ast.Name) else "")
        if not fname.startswith("assert") or not node.args:
            return False
        if fname in ("assertTrue", "assertFalse"):
            ok, _ = const_eval(node.args[0])
            return not ok and marker_const(node.args[0])
        if fname in ("assertIn", "assertNotIn", "assertEqual",
                     "assertNotEqual", "assertIs", "assertIsNot"):
            if len(node.args) < 2:
                return False
            a, b = node.args[0], node.args[1]
            oka, va = const_eval(a); okb, vb = const_eval(b)
            if oka and okb and va == vb:
                return False
            return marker_const(a) or marker_const(b)
        return marker_const(node.args[0])

    def any_assert(fn):
        def is_assert_call(n):
            if not isinstance(n, ast.Call):
                return False
            f = (n.func.attr if isinstance(n.func, ast.Attribute)
                 else n.func.id if isinstance(n.func, ast.Name) else "")
            return f.startswith("assert")
        return any(isinstance(n, ast.Assert) or is_assert_call(n)
                   for n in live_nodes(fn))

    def assert_live(fn):
        for node in live_nodes(fn):
            if isinstance(node, ast.Assert):
                ok, _ = const_eval(node.test)
                if ok:
                    continue
                if isinstance(node.test, ast.BoolOp) and isinstance(
                        node.test.op, ast.Or) and any(
                        const_eval(v)[0] and const_eval(v)[1]
                        for v in node.test.values):
                    continue
                if marker_const(node.test):
                    return True
            if isinstance(node, ast.Call) and assert_call_live(node):
                return True
            if isinstance(node, ast.For) and marker_const(node.iter):
                if any_assert(node):
                    return True
        return False

    def check_fn(fn):
        if not fn.name.startswith("test") or skipped(fn):
            return False
        return assert_live(fn) or (marker in fn.name and any_assert(fn))

    for node in tree.body:
        if isinstance(node, (ast.FunctionDef, ast.AsyncFunctionDef)):
            if check_fn(node):
                return True
        if isinstance(node, ast.ClassDef) and not skipped(node):
            methods = [n for n in node.body
                       if isinstance(n, (ast.FunctionDef, ast.AsyncFunctionDef))]
            if marker in node.name and any(
                    m.name.startswith("test") and not skipped(m)
                    and any_assert(m) for m in methods):
                return True
            if any(check_fn(m) for m in methods):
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
