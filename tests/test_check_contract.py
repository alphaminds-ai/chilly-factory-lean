import importlib.util, pathlib, tempfile, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location(
    "check_contract", ROOT / "scripts/factory/check_contract.py")
cc = importlib.util.module_from_spec(spec); spec.loader.exec_module(cc)
HIGH = """# SPEC-9
Risk: high
## Contract
- requires-1: dry-run on
- ensures-1: validator exits 0
- invariants-1: no secrets
- forbidden-1: live charge
- failure-1: fail closed; rollback: revert PR
## Evidence
| Clause | Evidence |
|---|---|
| requires-1 | test:tests/test_check_contract.py |
| ensures-1 | ci:php-wpcs-and-unit |
| invariants-1 | probe:secret-scan |
| forbidden-1 | test:tests/test_check_contract.py |
| failure-1 | probe:reviewer |
## Metrics
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
"""
class ContractTest(unittest.TestCase):
    def check(self, text, **kw):
        with tempfile.TemporaryDirectory() as d:
            p = pathlib.Path(d) / "SPEC-9.md"; p.write_text(text)
            return cc.check(p, root=ROOT, **kw)
    def test_high_contract_passes(self): self.assertEqual(self.check(HIGH), [])
    def test_missing_clause_fails(self):
        self.assertTrue(self.check(HIGH.replace("- forbidden-1: live charge\n", "")))
    def test_unmapped_clause_fails(self):
        self.assertTrue(self.check(HIGH.replace("| forbidden-1 | test:tests/test_check_contract.py |\n", "")))
    def test_missing_test_file_fails(self):
        self.assertTrue(self.check(HIGH.replace("tests/test_check_contract.py", "tests/nope.py")))
    def test_low_risk_short_contract(self):
        low = HIGH.replace("Risk: high", "Risk: low").replace("live charge","bad output").replace("secret-scan","reviewer")
        for line in ("- invariants-1: no secrets\n", "- failure-1: fail closed; rollback: revert PR\n"):
            low = low.replace(line, "")
        self.assertEqual(self.check(low), [])
    def test_weakening_needs_policy(self):
        weaker = HIGH.replace("no secrets", "few secrets")
        self.assertTrue(self.check(weaker, base_text=HIGH))
        self.assertEqual(self.check(weaker, base_text=HIGH, policy_approved=True), [])
    def test_fake_evidence_fails(self):
        self.assertTrue(self.check(HIGH.replace("ci:php-wpcs-and-unit","ci:nope")))
        self.assertTrue(self.check(HIGH.replace("probe:secret-scan","probe:nope")))
        self.assertTrue(self.check(HIGH.replace("test:tests/test_check_contract.py","test:/etc/passwd",1)))
    def test_duplicate_and_short_fail(self):
        self.assertTrue(self.check(HIGH+"- forbidden-1: nothing at all here\n"))
        self.assertTrue(self.check(HIGH.replace("no secrets","x")))
    def test_downgrade_fails(self):
        self.assertTrue(self.check(HIGH.replace("Risk: high","Risk: low"),base_text=HIGH))
        self.assertTrue(self.check(HIGH.replace("test:tests/test_check_contract.py","probe:reviewer",1),base_text=HIGH))
    def test_traversal_and_fake_fn_fail(self):
        self.assertTrue(self.check(HIGH.replace("test:tests/test_check_contract.py","test:tests/../AGENTS.md",1)))
        self.assertTrue(self.check(HIGH.replace("test:tests/test_check_contract.py","test:tests/test_check_contract.py::import",1)))
    def test_empty_clause_and_dup_risk_fail(self):
        self.assertTrue(self.check(HIGH.replace("- requires-1: dry-run on","- requires-1: \n- requires-2: dry-run on")))
        self.assertTrue(self.check("Risk: low\n"+HIGH))
    def test_low_risk_more_keywords_fail(self):
        low=HIGH.replace("Risk: high","Risk: low").replace("live charge","provisioning call")
        self.assertTrue(self.check(low))
if __name__ == "__main__": unittest.main()
