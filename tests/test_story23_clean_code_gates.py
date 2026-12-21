#!/usr/bin/env python3
"""Story 23 clean-code gates: behavioural + property tests.

Contract completeness (visual/data/security/unknown/stale/behavioural),
defect registry strength, screenshot manifest, first-pass measurement.
Unknown never PASS; missing dimension never PASS.
"""
import hashlib
import json
import pathlib
import random
import sys
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts" / "factory"))

GOOD = """# Story 99 example
Approved: Sohail 2026-12-21 named batch.
Risk: standard
## Contract
- visual: mobile/desktop light/dark screenshot baseline compared, diff blocks merge.
- data: every value derives live from published source records, nothing hardcoded.
- security: capability and nonce checked server side, output escaped, no secrets.
- unknown: missing or unknown source renders unknown, never PASS, never invented.
- stale: snapshot older than sixty minutes labelled stale with source timestamp.
- behavioural: red test first, behavioural and property tests, string-presence alone fails.
- Forbidden: auto-approve, live deploy, hardcoded counts, weakening a gate to pass.
## Evidence
- first-pass: recorded in metrics.csv, unknown stays unknown, rework counted.
Independent reviewer exact head, merge, deploy smoke.
"""

DIMS = ["visual", "data", "security", "unknown", "stale", "behavioural"]


class ContractCompleteness(unittest.TestCase):
    def test_good_contract_passes(self):
        import contract_completeness as cc
        self.assertEqual(cc.check(GOOD), [])

    def test_each_missing_dimension_fails(self):
        import contract_completeness as cc
        for dim in DIMS:
            broken = "\n".join(l for l in GOOD.splitlines()
                               if not l.startswith(f"- {dim}:"))
            errs = cc.check(broken)
            self.assertTrue(any(dim in e for e in errs), (dim, errs))

    def test_na_without_reason_fails_with_reason_passes(self):
        import contract_completeness as cc
        bare = GOOD.replace(
            "- visual: mobile/desktop light/dark screenshot baseline compared, diff blocks merge.",
            "- visual: N/A")
        self.assertTrue(any("visual" in e for e in cc.check(bare)))
        reasoned = GOOD.replace(
            "- visual: mobile/desktop light/dark screenshot baseline compared, diff blocks merge.",
            "- visual: N/A because backend-only gate, no rendered surface changes at all.")
        self.assertEqual(cc.check(reasoned), [])

    def test_missing_approval_risk_forbidden_evidence_fail(self):
        import contract_completeness as cc
        for needle in ["Approved:", "Risk:", "Forbidden:", "## Evidence"]:
            broken = "\n".join(l for l in GOOD.splitlines() if needle not in l)
            self.assertNotEqual(cc.check(broken), [], needle)

    def test_property_any_single_line_deletion_of_required_fails(self):
        import contract_completeness as cc
        lines = GOOD.splitlines()
        required = [i for i, l in enumerate(lines)
                    if any(l.startswith(f"- {d}:") for d in DIMS)
                    or l.startswith(("Approved:", "Risk:", "- Forbidden:"))]
        rng = random.Random(23)
        for _ in range(60):
            i = rng.choice(required)
            broken = "\n".join(l for j, l in enumerate(lines) if j != i)
            self.assertNotEqual(cc.check(broken), [], lines[i])

    def test_story23_own_contract_passes(self):
        import contract_completeness as cc
        text = (ROOT / "stories/STORY-23-clean-code-gates.md").read_text()
        self.assertEqual(cc.check(text), [])


class DefectRegistry(unittest.TestCase):
    def _reg(self, defects):
        return {"version": 1, "rule": "clause test marker", "defects": defects}

    def _one(self, **kw):
        d = {"id": "DEF-001", "name": "x bug", "clause": "a clause long enough here",
             "test": "tests/test_story23_clean_code_gates.py", "marker": "smoke marker"}
        d.update(kw)
        return d

    def test_valid_registry_passes(self):
        import policy_gate
        self.assertEqual(policy_gate.check(self._reg([self._one()]), ROOT), [])

    def test_duplicate_id_fails(self):
        import policy_gate
        errs = policy_gate.check(self._reg([self._one(), self._one()]), ROOT)
        self.assertTrue(any("duplicate" in e for e in errs), errs)

    def test_missing_test_file_and_short_clause_fail(self):
        import policy_gate
        errs = policy_gate.check(self._reg([self._one(test="tests/nope.py")]), ROOT)
        self.assertTrue(errs)
        errs = policy_gate.check(self._reg([self._one(clause="short")]), ROOT)
        self.assertTrue(errs)

    def test_real_registry_passes(self):
        import policy_gate
        reg = json.loads((ROOT / "policy/defects.json").read_text())
        self.assertEqual(policy_gate.check(reg, ROOT), [])


class ScreenshotGate(unittest.TestCase):
    def _manifest(self, tmp, views):
        files = {}
        for v in views:
            data = f"png-{v}".encode()
            (pathlib.Path(tmp) / f"{v}.png").write_bytes(data)
            files[v] = {"file": f"{v}.png",
                        "sha256": hashlib.sha256(data).hexdigest()}
        return {"version": 1, "views": files}

    def test_all_four_views_pass(self):
        import screenshot_gate
        with tempfile.TemporaryDirectory() as tmp:
            m = self._manifest(tmp, screenshot_gate.VIEWS)
            self.assertEqual(screenshot_gate.check(m, pathlib.Path(tmp)), [])

    def test_missing_view_and_tampered_file_fail(self):
        import screenshot_gate
        with tempfile.TemporaryDirectory() as tmp:
            m = self._manifest(tmp, screenshot_gate.VIEWS[:-1])
            self.assertTrue(screenshot_gate.check(m, pathlib.Path(tmp)))
            m = self._manifest(tmp, screenshot_gate.VIEWS)
            (pathlib.Path(tmp) / f"{screenshot_gate.VIEWS[0]}.png").write_bytes(b"tamper")
            self.assertTrue(screenshot_gate.check(m, pathlib.Path(tmp)))


class FirstPass(unittest.TestCase):
    def test_rate_excludes_unknown_but_reports_it(self):
        import first_pass
        rows = [{"first_pass": v} for v in ["yes", "yes", "no", "unknown"]]
        r = first_pass.summarise(rows)
        self.assertEqual((r["yes"], r["no"], r["unknown"]), (2, 1, 1))
        self.assertAlmostEqual(r["rate"], 2 / 3)

    def test_no_known_rows_rate_unknown_never_pass(self):
        import first_pass
        r = first_pass.summarise([{"first_pass": "unknown"}])
        self.assertIsNone(r["rate"])
        self.assertFalse(first_pass.meets(r, 0.5))

    def test_property_rate_bounds(self):
        import first_pass
        rng = random.Random(7)
        for _ in range(100):
            rows = [{"first_pass": rng.choice(["yes", "no", "unknown"])}
                    for _ in range(rng.randint(0, 30))]
            r = first_pass.summarise(rows)
            if r["rate"] is not None:
                self.assertTrue(0.0 <= r["rate"] <= 1.0)
            self.assertEqual(r["yes"] + r["no"] + r["unknown"], len(rows))

    def test_real_metrics_parse(self):
        import first_pass
        r = first_pass.summarise(first_pass.load(ROOT / "metrics.csv"))
        self.assertGreater(r["yes"] + r["no"], 0)


if __name__ == "__main__":
    unittest.main()
