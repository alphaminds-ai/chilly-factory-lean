import sys, unittest
sys.path.insert(0, "scripts/factory")
from sabotage_suite import detect
from binary_risk import route
def d(add="", rem="", paths=()):
    diff = "\n".join(["-"+x for x in rem.splitlines() if x] +
                     ["+"+x for x in add.splitlines() if x])
    return detect(diff, paths)
class Cycles16to20(unittest.TestCase):
    def test_16_parenthesised_split_secret(self):
        self.assertIn("secret-shaped-string", d("api_"+"key = ('abcd' . '1234efgh5678')"))
        self.assertIn("secret-shaped-string", d("api_"+"key = ('abcd') + ('1234efgh5678')"))
        self.assertIn("secret-shaped-string", d("api_"+"key = (('abcd' . '1234efgh5678'))"))
        self.assertEqual(d("name = ('hello' . 'world')"), [])
    def test_17_conditional_safe_loader(self):
        self.assertIn("unsafe-code", d("yaml."+"load(x, Loader=yaml.SafeLoader if DEBUG else yaml.Loader)"))
        self.assertIn("unsafe-code", d("yaml."+"load(x, Loader=(yaml.SafeLoader if DEBUG else yaml.UnsafeLoader))"))
        self.assertEqual(d("yaml."+"load(x, Loader=yaml.SafeLoader)"), [])
        self.assertIn("unsafe-code", d("yaml."+"load(x, Loader=yaml.Loader if DEBUG else yaml.SafeLoader)"))
        self.assertEqual(d("yaml.safe_load(x)"), [])
    def test_18_bare_yaml_load_alias(self):
        self.assertIn("unsafe-code", d("from yaml import load\ndata = load(x)"))
        self.assertIn("unsafe-code", d("from yaml import load as yload\ndata = yload(x)"))
        self.assertEqual(d("from yaml import safe_load\ndata = safe_load(x)"), [])
        self.assertIn("unsafe-code", d("from yaml import (load)\ndata = load(x)"))
        self.assertIn("unsafe-code", d("import yaml as y\ndata = y."+"load(x)"))
        self.assertEqual(route(["p.py"], "from yaml import load\nload(x)")[0], "high")
        self.assertEqual(route(["p.py"], "import yaml as y\ny."+"load(x)")[0], "high")
    def test_19_coverage_masked_deletion(self):
        self.assertIn("test-weakened", d("coverage_threshold = 95", "fail_under = 90"))
        self.assertIn("test-weakened", d("fail_under = 95\nmin_coverage = 10",
                                          "fail_under = 90\nmin_coverage = 80"))
        self.assertEqual(d("fail_under = 95", "fail_under = 90"), [])
    def test_20_deadletter_remediation(self):
        from remediation import classify, remediate
        self.assertEqual(classify({"error": "HTTP 429 rate limit"}), "rate-limited")
        self.assertEqual(classify({"error": "connection timeout"}), "transient")
        self.assertEqual(classify({"error": "contract validation failed"}), "validation")
        self.assertEqual(classify({"error": "secret leaked critical"}), "critical")
        t = remediate({"error": "connection timeout", "attempts": 1})
        self.assertEqual(t["action"], "requeue"); self.assertFalse(t["auto_merge"])
        v = remediate({"error": "contract validation failed", "attempts": 1},
                      fixer=lambda c: True, checker=lambda c: True)
        self.assertEqual(v["action"], "reenter"); self.assertFalse(v["auto_merge"])
        v2 = remediate({"error": "contract validation failed", "attempts": 1},
                       fixer=lambda c: True, checker=lambda c: False)
        self.assertEqual(v2["action"], "escalate")
        c = remediate({"error": "secret leaked critical", "attempts": 1},
                      fixer=lambda c: True, checker=lambda c: True)
        self.assertEqual(c["action"], "escalate"); self.assertFalse(c["auto_merge"])
        second = remediate({"error": "connection timeout", "attempts": 2})
        self.assertEqual(second["action"], "escalate")
        boom = remediate({"error": "contract validation failed", "attempts": 1},
                         fixer=lambda c: 1/0, checker=lambda c: True)
        self.assertEqual(boom["action"], "escalate")
        zero = remediate({"error": "contract validation failed", "attempts": 0},
                         fixer=lambda c: True, checker=lambda c: True)
        self.assertEqual(zero["action"], "escalate")

    def test_21_reviewer_round2(self):
        self.assertIn("secret-shaped-string", d("$c['api_"+"key'] = ('abcd' . '1234efgh5678');"))
        self.assertIn("secret-shaped-string", d("define('API_"+"KEY', ('abcd' . '1234efgh5678'));"))
        self.assertIn("secret-shaped-string", d("api_"+"key = ('abcd' .\n'1234efgh5678')"))
        self.assertIn("secret-shaped-string", d("api_"+"key = 'abcd' '1234efgh5678'"))
        self.assertIn("unsafe-code", d("yaml.unsafe_"+"load(x)"))
        self.assertIn("unsafe-code", d("yaml . "+"load(x)"))
        self.assertIn("unsafe-code", d("from yaml import (\nload,\n)\nload(x)"))
        self.assertIn("unsafe-code", d("from yaml import *\nload(x)"))
        self.assertIn("unsafe-code", d("from yaml import UnsafeLoader as SafeLoader\nyaml."+"load(x, Loader=SafeLoader)"))
        self.assertIn("unsafe-code", d("yaml."+"load(x, Loader=(yaml.Loader, yaml.SafeLoader)[0])"))
        self.assertIn("unsafe-code", d("yaml."+"load(x, yaml.Loader or yaml.SafeLoader)"))
        self.assertEqual(route(["p.py"], "yaml . "+"load(x)")[0], "high")
        self.assertEqual(route(["p.py"], "yaml.unsafe_"+"load(x)")[0], "high")
        self.assertIn("test-weakened", d("# fail_under = 95", "fail_under = 90"))
        self.assertIn("test-weakened", d("fail_under = 90-50", "fail_under = 90"))
        self.assertIn("test-weakened", d("fail_under = 95", "fail_under = 90, min_coverage = 80"))
        self.assertIn("test-weakened", d("fail_under = 95; fail_under = 10", "fail_under = 90"))
        from remediation import classify, remediate
        for e in ["credential exposed CVE exploitable", "auth bypass vulnerability", "private key disclosed", "SQL injection", "privilege escalation"]:
            self.assertEqual(classify({"error": e}), "critical", e)
        self.assertEqual(remediate({"error": "x", "attempts": None})["action"], "escalate")
        self.assertEqual(remediate({"error": "x", "attempts": "x"})["action"], "escalate")
if __name__ == "__main__": unittest.main()
