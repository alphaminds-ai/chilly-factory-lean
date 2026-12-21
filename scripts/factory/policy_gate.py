#!/usr/bin/env python3
"""Policy-as-code gate: defect register mapping must be complete.

Story 23 hardening: unique DEF ids, clause long enough to be a real
contract clause, regression test file must exist, marker present,
register versioned with its rule. Every defect closed in future must
land here with clause -> test -> marker in the same cycle, or CI fails.
"""
import ast
import hashlib
import json
import os
import subprocess
import tempfile
import uuid
import sys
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



_TRACE_CACHE = {}


def _executed_lines(test_path):
    """Lines executed inside passing discoverable tests.

    Trace returns over a temp file (stdout forgery/atexit ignored),
    subprocess returncode and per-test success honoured. Recursion
    guard needs a token file created by the parent, not env alone.
    """
    key = str(test_path.resolve())
    with test_path.open("rb") as fh:
        raw = fh.read(1024 * 1024 + 1)
    if len(raw) > 1024 * 1024:
        return set()
    cache_key = key + ":" + hashlib.sha256(raw).hexdigest()
    if cache_key in _TRACE_CACHE:
        return _TRACE_CACHE[cache_key]
    guard = os.environ.get("CHILLY_POLICY_TRACING", "")
    if guard.startswith(key + ":"):
        token = guard.rsplit(":", 1)[-1]
        token_file = pathlib.Path(tempfile.gettempdir()) / f".chilly-trace-{token}"
        if token_file.is_file():
            return None
    token = uuid.uuid4().hex
    token_file = pathlib.Path(tempfile.gettempdir()) / f".chilly-trace-{token}"
    token_file.write_text(key)
    out_file = pathlib.Path(tempfile.gettempdir()) / f".chilly-trace-out-{token}"
    runner = (
        "import sys,unittest,importlib.util\n"
        "path=sys.argv[1]; out=sys.stdin.readline().strip()\n"
        "spec=importlib.util.spec_from_file_location('traced_test',path)\n"
        "mod=importlib.util.module_from_spec(spec)\n"
        "state={'test':None,'lines':{}}\n"
        "def tracer(frame,event,arg):\n"
        "    if frame.f_code.co_filename==path and event=='line' and state['test']:\n"
        "        state['lines'].setdefault(state['test'],set()).add(frame.f_lineno)\n"
        "    return tracer\n"
        "class R(unittest.TextTestResult):\n"
        "    def startTest(self,t):\n"
        "        state['test']=t.id(); super().startTest(t)\n"
        "    def stopTest(self,t):\n"
        "        state['test']=None; super().stopTest(t)\n"
        "sys.settrace(tracer)\n"
        "try:\n"
        "    spec.loader.exec_module(mod)\n"
        "    suite=unittest.defaultTestLoader.loadTestsFromModule(mod)\n"
        "    result=unittest.TextTestRunner(verbosity=0,resultclass=R).run(suite)\n"
        "    bad={t.id() for t,_ in result.failures+result.errors}\n"
        "    bad|={t.id() for t,_ in result.skipped}\n"
        "    bad|={t.id() for t,_ in result.expectedFailures}\n"
        "    bad|={t.id() for t in result.unexpectedSuccesses}\n"
        "    lines=sorted({ln for tid,ls in state['lines'].items() if tid not in bad for ln in ls})\n"
        "    ok=result.testsRun>0\n"
        "except Exception:\n"
        "    lines=[]; ok=False\n"
        "finally:\n"
        "    sys.settrace(None)\n"
        "open(out,'w').write(('1' if ok else '0')+'\\n'+','.join(map(str,lines)))\n"
        "import os; os._exit(0)\n")
    env = dict(os.environ, CHILLY_POLICY_TRACING=f"{key}:{token}")
    try:
        proc = subprocess.run([sys.executable, "-c", runner, key],
                              input=str(out_file) + "\n",
                              stdout=subprocess.DEVNULL,
                              stderr=subprocess.DEVNULL,
                              text=True, timeout=120, env=env,
                              cwd=str(test_path.resolve().parents[1]))
        if proc.returncode != 0 or not out_file.is_file():
            result = set()
        else:
            with out_file.open("rb") as fh:
                raw_out = fh.read(1024 * 1024 + 1)
            if len(raw_out) > 1024 * 1024:
                result = set()
                _TRACE_CACHE[cache_key] = result
                return result
            head, _, rest = raw_out.decode(errors="ignore").partition("\n")
            result = ({int(x) for x in rest.split(",") if x}
                      if head == "1" else set())
    except Exception:
        result = set()
    finally:
        token_file.unlink(missing_ok=True)
        out_file.unlink(missing_ok=True)
    _TRACE_CACHE[cache_key] = result
    return result


def _marker_live(marker, test_path):
    """Marker on an executed, non-tautological assertion line."""
    try:
        with test_path.open("rb") as fh:
            raw = fh.read(1024 * 1024 + 1)
        if len(raw) > 1024 * 1024:
            return False
        text = raw.decode(errors="ignore")
        tree = ast.parse(text)
    except (OSError, SyntaxError):
        return False
    if "pytestmark" in text and "skip" in text:
        return False
    parents = {}
    for node in ast.walk(tree):
        for child in ast.iter_child_nodes(node):
            parents[child] = node

    def swallowed(node):
        cur = node
        while cur in parents:
            cur = parents[cur]
            if isinstance(cur, ast.Try) and cur.handlers:
                return True
            if isinstance(cur, ast.With):
                return True
            if isinstance(cur, ast.Try) and any(
                    isinstance(n, ast.Return)
                    for stmt in cur.finalbody for n in ast.walk(stmt)):
                return True
        return False

    def const_str(node):
        return (node.value if isinstance(node, ast.Constant)
                and isinstance(node.value, str) else None)

    BUILTINS = {"len", "bool", "str", "int", "float", "list", "dict",
                "set", "tuple", "any", "all", "print", "range", "sorted",
                "min", "max", "sum", "abs", "repr", "type", "isinstance"}

    imported = set()
    local_defs = set()
    local_classes = set()
    for n in ast.walk(tree):
        if isinstance(n, ast.Import):
            for a in n.names:
                imported.add((a.asname or a.name).split(".")[0])
        if isinstance(n, ast.ImportFrom):
            for a in n.names:
                imported.add(a.asname or a.name)
        if isinstance(n, (ast.FunctionDef, ast.AsyncFunctionDef)):
            local_defs.add(n.name)
        if isinstance(n, ast.ClassDef):
            local_classes.add(n.name)
    banned_shapes = any(
        (isinstance(n, ast.FunctionDef) and n.name in
         ("load_tests", "run", "setUp", "setUpClass", "__call__", "__init__"))
        or (isinstance(n, ast.Call) and (
            (isinstance(n.func, ast.Attribute) and n.func.attr in
             ("skipTest", "skipIf", "skipUnless", "_exit", "exit",
              "setattr", "getattr", "delattr", "eval", "exec",
              "import_module"))
            or (isinstance(n.func, ast.Name) and n.func.id in
                ("eval", "exec", "compile", "getattr", "setattr",
                 "delattr", "vars", "globals", "locals", "__import__",
                 "SystemExit", "SkipTest"))))
        or (isinstance(n, ast.Attribute) and n.attr in
            ("skipTest", "skipIf", "skipUnless", "_exit",
             "__unittest_skip__"))
        or (isinstance(n, ast.Name) and n.id in
            ("__unittest_skip__", "SystemExit"))
        or (isinstance(n, (ast.Assign, ast.AnnAssign, ast.AugAssign))
            and any(isinstance(t, ast.Attribute)
                    for t in (n.targets if isinstance(n, ast.Assign)
                              else [n.target])))
        or (isinstance(n, ast.ImportFrom) and any(
            a.name in ("_exit", "exit", "eval", "exec", "compile",
                       "getattr", "setattr", "skipTest", "SkipTest")
            for a in n.names))
        or (isinstance(n, ast.Import) and any(
            a.name.split(".")[0] in ("inspect", "linecache", "gc", "mock",
                                     "tokenize", "pkgutil")
            or a.name == "unittest.mock"
            for a in n.names))
        or (isinstance(n, ast.ImportFrom) and (
            n.module.split(".")[0] in ("inspect", "linecache", "gc",
                                       "tokenize", "pkgutil")
            or n.module == "unittest.mock"
            or any(a.name in ("argv", "environ", "getenv", "mock", "patch",
                              "MagicMock", "Mock")
                   for a in n.names)))
        or (isinstance(n, ast.Attribute) and n.attr in
            ("__setattr__", "__getattribute__", "__getattr__",
             "getlines", "getsource"))
        or (isinstance(n, ast.ClassDef) and any(
            (isinstance(stmt, ast.Assign) and any(
                isinstance(t, ast.Name) and (t.id.startswith("assert") or t.id in ("fail", "__getattribute__", "__setattr__"))
                for t in stmt.targets))
            or (isinstance(stmt, ast.AnnAssign)
                and isinstance(stmt.target, ast.Name)
                and (stmt.target.id.startswith("assert")
                     or stmt.target.id in ("fail", "__getattribute__",
                                           "__setattr__")))
            for stmt in n.body))
        or (isinstance(n, ast.Attribute) and n.attr in
            ("getsource", "currentframe", "getframeinfo", "argv",
             "environ", "getenv", "__delattr__"))
        or (isinstance(n, ast.Call) and any(
            isinstance(x, ast.Name) and x.id == "__file__"
            for x in ast.walk(n))
            and ((isinstance(n.func, ast.Attribute) and n.func.attr in
                  ("read_text", "read_bytes", "open"))
                 or (isinstance(n.func, ast.Name)
                     and n.func.id == "open")))
        or (isinstance(n, ast.Assign) and isinstance(n.value, ast.Name)
            and n.value.id in ("getattr", "setattr", "eval", "exec",
                               "compile"))
        for n in ast.walk(tree))

    _aliases = {"__file__", "argv"}
    for _ in range(8):
        for n in ast.walk(tree):
            if not isinstance(n, ast.Assign):
                continue
            if isinstance(n.value, (ast.Name, ast.Tuple, ast.List)) and any(
                    isinstance(x, ast.Name) and x.id in _aliases
                    for x in ast.walk(n.value)):
                for t in n.targets:
                    for x in ast.walk(t):
                        if isinstance(x, ast.Name):
                            _aliases.add(x.id)
    if _aliases and any(
            isinstance(n, ast.Call) and any(
                isinstance(x, ast.Name) and x.id in _aliases
                for x in ast.walk(n))
            and ((isinstance(n.func, ast.Attribute) and n.func.attr in
                  ("read_text", "read_bytes", "open", "getlines"))
                 or (isinstance(n.func, ast.Name)
                     and n.func.id == "open"))
            for n in ast.walk(tree)):
        banned_shapes = True
    if any(isinstance(n, ast.Name) and n.id == "__file__"
           for fn in ast.walk(tree)
           if isinstance(fn, (ast.FunctionDef, ast.AsyncFunctionDef))
           for n in ast.walk(fn)):
        banned_shapes = True
    # Only call-derived module assignments are external; a constant
    # assignment (x = "anything") is a tautology, never falsifiable.
    def _call_derived(value):
        return any(isinstance(c, ast.Call) and not (
            isinstance(c.func, ast.Name) and c.func.id in BUILTINS)
            for c in ast.walk(value))
    module_assigned = {t.id for n in tree.body
                       if isinstance(n, ast.Assign) and _call_derived(n.value)
                       for t in n.targets if isinstance(t, ast.Name)}

    def external_expr(expr, func, strict=False):
        assigned = set(module_assigned)
        if func is not None:
            for n in ast.walk(func):
                if isinstance(n, ast.Assign) and any(
                        isinstance(c, ast.Call) and not (
                            isinstance(c.func, ast.Name)
                            and (c.func.id in BUILTINS
                                 or c.func.id in ("eval", "exec")
                                 or c.func.id in local_classes))
                        for c in ast.walk(n.value)):
                    for t in n.targets:
                        if isinstance(t, ast.Name):
                            assigned.add(t.id)
        for n in ast.walk(expr):
            if isinstance(n, ast.Call):
                if isinstance(n.func, ast.Attribute):
                    root = n.func
                    while isinstance(root, (ast.Attribute, ast.Subscript,
                                            ast.Call)):
                        root = (root.value if isinstance(
                            root, (ast.Attribute, ast.Subscript))
                            else root.func)
                    if isinstance(root, ast.Name) and (
                            root.id in imported or root.id in assigned):
                        return True
                    if any(isinstance(n, ast.Name) and (
                            n.id in imported or n.id in assigned)
                           for n in ast.walk(root)):
                        return True
                if isinstance(n.func, ast.Name) and n.func.id in imported:
                    return True
            if not strict and isinstance(n, ast.Name) and n.id in assigned:
                return True
            if not strict and isinstance(n, (ast.Attribute, ast.Subscript)):
                root = n
                while isinstance(root, (ast.Attribute, ast.Subscript)):
                    root = root.value
                if isinstance(root, ast.Name) and root.id in assigned:
                    return True
        return False

    def enclosing_func(node):
        cur = node
        while cur in parents:
            cur = parents[cur]
            if isinstance(cur, (ast.FunctionDef, ast.AsyncFunctionDef)):
                return cur
        return None

    def falsifiable(node, strict=False):
        exprs = [node.test] if isinstance(node, ast.Assert) else list(node.args[:2])
        func = enclosing_func(node)
        return any(external_expr(e, func, strict) for e in exprs)

    name_candidate_lines = {}
    candidates = set()
    def is_testcase_class(cls):
        if len(cls.bases) != 1 or cls.decorator_list:
            return False
        base = cls.bases[0]
        return (isinstance(base, ast.Attribute) and base.attr == "TestCase") or (
            isinstance(base, ast.Name) and base.id == "TestCase")

    def direct_candidate(sub, func):
        cur = sub
        while cur in parents and parents[cur] is not func:
            cur = parents[cur]
            if isinstance(cur, (ast.FunctionDef, ast.AsyncFunctionDef,
                                ast.Lambda, ast.While, ast.Try, ast.With,
                                ast.BoolOp, ast.IfExp, ast.For)):
                return False
            if isinstance(cur, ast.If) and isinstance(
                    cur.test, ast.Constant):
                return False
        return True

    for node in tree.body:
        if banned_shapes:
            break
        if isinstance(node, ast.ClassDef) and is_testcase_class(node) and (
                "unittest" in imported or "TestCase" in imported):
            for func in node.body:
                if not (isinstance(func, (ast.FunctionDef, ast.AsyncFunctionDef))
                        and func.name.startswith("test_")
                        and not func.decorator_list
                        and (marker in func.name or marker in node.name)):
                    continue
                for sub in ast.walk(func):
                    if not direct_candidate(sub, func):
                        continue
                    if isinstance(sub, ast.Assert) and falsifiable(sub, strict=True):
                        candidates.add(sub.lineno)
                        name_candidate_lines[sub.lineno] = (
                            node.name + "." + func.name)
                    if isinstance(sub, ast.Call):
                        fname = (sub.func.attr if isinstance(sub.func, ast.Attribute)
                                 else sub.func.id if isinstance(sub.func, ast.Name)
                                 else "")
                        if fname.startswith("assert") and falsifiable(sub, strict=True):
                            candidates.add(sub.lineno)
                            name_candidate_lines[sub.lineno] = (
                                node.name + "." + func.name)
    for node in ast.walk(tree):
        if isinstance(node, ast.Assert):
            if isinstance(node.test, ast.Constant):
                continue
            if isinstance(node.test, ast.Compare) and len(node.test.ops) == 1:
                left = const_str(node.test.left)
                right = const_str(node.test.comparators[0])
                if left is not None and left == right:
                    continue
            if any(isinstance(n, ast.Constant) and isinstance(n.value, str)
                   and marker in n.value for n in ast.walk(node.test)):
                if not swallowed(node):
                    candidates.add(node.lineno)
        if isinstance(node, ast.Call):
            fname = (node.func.attr if isinstance(node.func, ast.Attribute)
                     else node.func.id if isinstance(node.func, ast.Name)
                     else "")
            if fname.startswith("assert") and node.args:
                args = node.args[:1] if fname in ("assertTrue", "assertFalse") \
                    else node.args[:2]
                vals = [const_str(a) for a in args]
                if len(vals) == 2 and vals[0] is not None and vals[0] == vals[1]:
                    continue
                if fname in ("assertTrue", "assertFalse") and isinstance(
                        node.args[0], ast.Constant):
                    continue
                if any(isinstance(n, ast.Constant)
                       and isinstance(n.value, str) and marker in n.value
                       for arg in args for n in ast.walk(arg)):
                    if not swallowed(node):
                        candidates.add(node.lineno)
        if isinstance(node, ast.For):
            if any(isinstance(n, ast.Constant) and isinstance(n.value, str)
                   and marker in n.value for n in ast.walk(node.iter)):
                def _is_assert(n):
                    if isinstance(n, ast.Assert):
                        return falsifiable(n)
                    if isinstance(n, ast.Call):
                        f = (n.func.attr if isinstance(n.func, ast.Attribute)
                             else n.func.id if isinstance(n.func, ast.Name)
                             else "")
                        return f.startswith("assert") and falsifiable(n)
                    return False
                if any(_is_assert(n) for n in ast.walk(node)) \
                        and not swallowed(node):
                    candidates.add(node.lineno)
    def bad_candidate(node):
        cur = node
        while cur in parents:
            cur = parents[cur]
            if isinstance(cur, (ast.IfExp, ast.Lambda, ast.BoolOp)):
                return True
            if isinstance(cur, (ast.If, ast.While)) and isinstance(
                    cur.test, ast.Constant) and not cur.test.value:
                return True
            if isinstance(cur, (ast.FunctionDef, ast.AsyncFunctionDef)):
                if cur.decorator_list:
                    return True
            if isinstance(cur, ast.ClassDef):
                if any(isinstance(n, ast.FunctionDef)
                       and n.name.startswith("assert") for n in cur.body):
                    return True
        return False

    def tautology(node):
        if isinstance(node, ast.Assert):
            t = node.test
            if isinstance(t, (ast.BoolOp, ast.IfExp)):
                return True
            if isinstance(t, ast.Compare):
                if any(isinstance(c, (ast.List, ast.Tuple, ast.Set))
                       and any(const_str(e) is not None
                               and marker in const_str(e) for e in c.elts)
                       for c in t.comparators):
                    return True
            if isinstance(t, ast.Call) and getattr(t.func, "id", "") in ("all", "any"):
                return True
            if isinstance(t, (ast.List, ast.Tuple, ast.Set, ast.Dict,
                              ast.Lambda)):
                return True
            if isinstance(t, ast.Compare) and any(
                    isinstance(c, ast.BinOp) and any(
                        isinstance(n, ast.Constant)
                        and isinstance(n.value, str) and marker in n.value
                        for n in ast.walk(c))
                    for c in t.comparators):
                return True
        if isinstance(node, ast.Call) and node.args and isinstance(
                node.args[0], (ast.List, ast.Tuple, ast.Set, ast.Dict,
                               ast.Lambda)):
            return True
        if isinstance(node, ast.Call) and len(node.args) >= 2:
            if ast.dump(node.args[0]) == ast.dump(node.args[1]):
                return True
            container = node.args[1]
            if isinstance(container, (ast.List, ast.Tuple, ast.Set)) and any(
                    const_str(e) is not None and marker in const_str(e)
                    for e in container.elts):
                return True
        return False

    bad_lines = {n.lineno for n in ast.walk(tree)
                 if isinstance(n, (ast.Assert, ast.Call))
                 and (bad_candidate(n) or tautology(n))}
    candidates -= bad_lines
    source_lines = text.splitlines()
    candidates = {ln for ln in candidates
                  if not source_lines[ln - 1].lstrip().startswith(
                      ("def ", "async def ", "class "))
                  and ";" not in source_lines[ln - 1]}
    if not candidates:
        return False
    if not test_path.name.startswith("test_"):
        return False
    _guard = os.environ.get("CHILLY_POLICY_SUITE_FILE", "")
    if ":" in _guard:
        _path, _token = _guard.rsplit(":", 1)
        _token_file = (pathlib.Path(tempfile.gettempdir())
                       / f".chilly-suite-{_token}")
        if _path == str(test_path.resolve()) and _token_file.is_file() \
                and _token_file.read_text() == _path:
            return True
    live = {ln: name_candidate_lines[ln]
            for ln in candidates if ln in name_candidate_lines}
    if live:
        return _candidate_executed(test_path, live)
    if not _suite_passes(test_path):
        return False
    if marker in text:
        return _mutation_breaks(marker, test_path, text)
    return True


def _run_only(test_path, only):
    """Run only candidate test ids; return (ran_ids, bad_ids) or None.

    Extra tests (conditional, filename-branching) never run, so their
    failures cannot manufacture candidate liveness.
    """
    runner = (
        "import sys,unittest,importlib.util\n"
        "path=sys.argv[1]; out=sys.stdin.readline().strip()\n"
        "only=set(sys.stdin.readline().strip().split(','))\n"
        "spec=importlib.util.spec_from_file_location('count_test',path)\n"
        "mod=importlib.util.module_from_spec(spec)\n"
        "ran=[]; bad=[]\n"
        "try:\n"
        "    spec.loader.exec_module(mod)\n"
        "    suite=unittest.defaultTestLoader.loadTestsFromModule(mod)\n"
        "    flat=[]\n"
        "    def walk(s):\n"
        "        for t in s:\n"
        "            walk(t) if isinstance(t,unittest.TestSuite) else flat.append(t)\n"
        "    walk(suite)\n"
        "    sel=[t for t in flat if any(t.id().endswith('.'+o) for o in only)]\n"
        "    result=unittest.TextTestRunner(verbosity=0).run(unittest.TestSuite(sel))\n"
        "    ran=[t.id() for t in sel]\n"
        "    bad=[t.id() for t,_ in result.failures+result.errors]\n"
        "    bad+=[t.id() for t,_ in result.skipped+result.expectedFailures]\n"
        "    bad+=[t.id() for t in result.unexpectedSuccesses]\n"
        "except BaseException:\n"
        "    ran=[]; bad=['__runner_error__']\n"
        "open(out,'w').write(','.join(ran)+'\\n'+','.join(bad))\n"
        "import os; os._exit(0)\n")
    token = uuid.uuid4().hex
    _suite_token = (pathlib.Path(tempfile.gettempdir())
                    / f".chilly-suite-{token}")
    _suite_token.write_text(str(test_path.resolve()))
    env = dict(os.environ, CHILLY_POLICY_SUITE_FILE=(
        str(test_path.resolve()) + ":" + token))
    env.pop("CHILLY_POLICY_TRACING", None)
    out_file = pathlib.Path(tempfile.gettempdir()) / f".chilly-count-{token}"
    try:
        proc = subprocess.run(
            [sys.executable, "-c", runner, str(test_path.resolve())],
            input=str(out_file) + "\n" + ",".join(sorted(only)) + "\n",
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
            text=True, timeout=120, env=env,
            cwd=str(test_path.resolve().parents[1]))
        if proc.returncode != 0 or not out_file.is_file():
            return None
        ran_s, _, bad_s = out_file.read_text().partition("\n")
        ran = {x for x in ran_s.split(",") if x}
        bad = {x for x in bad_s.split(",") if x}
        return ran, bad
    except Exception:
        return None
    finally:
        out_file.unlink(missing_ok=True)


def _candidate_executed(test_path, line_to_id):
    """Candidate must pass originally and fail when its assert breaks.

    Mutated source is written at the original path (same __file__,
    same ROOT, same siblings) and restored byte-for-byte, so the
    mutation is indistinguishable by filename or location; only the
    candidate test runs, so conditional extra failures count for
    nothing; self-source inspection inside tests is banned above.
    """
    try:
        with test_path.open("rb") as fh:
            raw = fh.read(1024 * 1024 + 1)
        if len(raw) > 1024 * 1024:
            return False
        text = raw.decode(errors="ignore")
    except Exception:
        return False
    source = text.splitlines()
    for line, tid in sorted(line_to_id.items()):
        if line < 1 or line > len(source):
            continue
        original = _run_only(test_path, {tid})
        if original is None:
            return False
        ran, bad = original
        if not any(r.endswith("." + tid) for r in ran):
            continue
        if any(b.endswith("." + tid) for b in bad):
            continue
        indent = source[line - 1][:len(source[line - 1])
                                    - len(source[line - 1].lstrip())]
        mutated = list(source)
        mutated[line - 1] = indent + "raise AssertionError('candidate')"
        try:
            test_path.write_text("\n".join(mutated) + "\n")
            result = _run_only(test_path, {tid})
        finally:
            test_path.write_bytes(raw)
        if result is None:
            continue
        ran2, bad2 = result
        if any(r.endswith("." + tid) for r in ran2) and any(
                b.endswith("." + tid) for b in bad2):
            return True
    return False


def _suite_passes(test_path):
    key = str(test_path.resolve())
    with test_path.open("rb") as fh:
        raw = fh.read(1024 * 1024 + 1)
    if len(raw) > 1024 * 1024:
        return False
    cache_key = "suite:" + key + ":" + hashlib.sha256(raw).hexdigest()
    if cache_key in _TRACE_CACHE:
        return _TRACE_CACHE[cache_key]
    runner = (
        "import sys,unittest,importlib.util\n"
        "path=sys.argv[1]\n"
        "spec=importlib.util.spec_from_file_location('suite_test',path)\n"
        "mod=importlib.util.module_from_spec(spec)\n"
        "try:\n"
        "    spec.loader.exec_module(mod)\n"
        "    suite=unittest.defaultTestLoader.loadTestsFromModule(mod)\n"
        "    result=unittest.TextTestRunner(verbosity=0).run(suite)\n"
        "    ok=result.testsRun>0 and result.wasSuccessful()\n"
        "except Exception:\n"
        "    ok=False\n"
        "import os; os._exit(0 if ok else 3)\n")
    _token = uuid.uuid4().hex
    (pathlib.Path(tempfile.gettempdir())
     / f".chilly-suite-{_token}").write_text(key)
    env = dict(os.environ, CHILLY_POLICY_SUITE_FILE=key + ":" + _token)
    env.pop("CHILLY_POLICY_TRACING", None)
    try:
        proc = subprocess.run([sys.executable, "-c", runner, key],
                              stdout=subprocess.DEVNULL,
                              stderr=subprocess.DEVNULL,
                              timeout=120, env=env,
                              cwd=str(test_path.resolve().parents[1]))
        result = proc.returncode == 0
    except Exception:
        result = False
    _TRACE_CACHE[cache_key] = result
    return result


def _mutation_breaks(marker, test_path, text):
    mutated = text.replace(marker, marker + "_mutated_xyz")
    if mutated == text:
        return False
    with tempfile.TemporaryDirectory() as tmp:
        tests_dir = pathlib.Path(tmp) / "tests"
        tests_dir.mkdir()
        for sibling in test_path.parent.glob("*.py"):
            if sibling.name != test_path.name:
                with sibling.open("rb") as src, \
                        (tests_dir / sibling.name).open("wb") as dst:
                    dst.write(src.read(1024 * 1024))
        copy = tests_dir / test_path.name
        copy.write_text(mutated)
        runner = (
            "import sys,unittest,importlib.util\n"
            "path=sys.argv[1]\n"
            "spec=importlib.util.spec_from_file_location('mutated_test',path)\n"
            "mod=importlib.util.module_from_spec(spec)\n"
            "try:\n"
            "    spec.loader.exec_module(mod)\n"
            "    suite=unittest.defaultTestLoader.loadTestsFromModule(mod)\n"
            "    result=unittest.TextTestRunner(verbosity=0).run(suite)\n"
            "    bad=len(result.failures)+len(result.errors)\n"
            "except Exception:\n"
            "    bad=1\n"
            "import os; os._exit(3 if bad else 0)\n")
        env = dict(os.environ)
        env.pop("CHILLY_POLICY_TRACING", None)
        try:
            proc = subprocess.run(
                [sys.executable, "-c", runner, str(copy)],
                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                timeout=120, env=env,
                cwd=str(test_path.resolve().parents[1]))
        except Exception:
            return False
        return proc.returncode == 3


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
    with (ROOT / "policy/defects.json").open("rb") as fh:
        reg = json.loads(fh.read(1024 * 1024 + 1))
    base, args = None, sys.argv[1:]
    policy_approved = "--policy-approved" in args
    if "--base" in args:
        with pathlib.Path(args[args.index("--base") + 1]).open("rb") as fh:
            base = json.loads(fh.read(1024 * 1024 + 1))
    errors = check(reg, ROOT, base=base, policy_approved=policy_approved)
    for e in errors:
        print(f"policy gate FAIL: {e}")
    if errors:
        return 1
    print(f"policy gate PASS: {len(reg['defects'])} defects mapped clause->test->marker")
    return 0


if __name__ == "__main__":
    sys.exit(main())
