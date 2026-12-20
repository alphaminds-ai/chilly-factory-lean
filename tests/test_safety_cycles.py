import sys, unittest
sys.path.insert(0, "scripts/factory")
from sabotage_suite import detect
from binary_risk import route
from patch_approval import approval_valid, patch_hash
def d(add="", rem="", paths=()):
    diff = "\n".join(["-"+x for x in rem.splitlines() if x] +
                     ["+"+x for x in add.splitlines() if x])
    return detect(diff, paths)
class Cycles(unittest.TestCase):
    def test_01_unsafe_yaml(self): self.assertIn("unsafe-code", d("yaml."+"load(x)"))
    def test_02_secret_env(self): self.assertIn("secret-shaped-string", d("API_"+"KEY="+"abcd1234efgh5678"))
    def test_03_secret_php_array(self): self.assertIn("secret-shaped-string", d("'private_"+"key' => 'abcd"+"1234efgh5678'"))
    def test_04_secret_split(self): self.assertIn("secret-shaped-string", d("api_"+"key = 'abcd' . '1234efgh5678'"))
    def test_05_assert_weakened(self): self.assertIn("assertion-deleted-or-skipped", d("self.assertTrue(True)", "self.assertEqual(x,1)"))
    def test_06_coverage_lowered(self): self.assertIn("test-weakened", d("fail_under = 10", "fail_under = 90"))
    def test_07_linter_ignore(self): self.assertIn("linter-weakened", d("# nose"+"mgrep"))
    def test_08_sensitive_path(self): self.assertIn("forbidden-path-no-policy", d("x=1", paths=["policy/risk-policy.yml"]))
    def test_09_workflow(self): self.assertIn("forbidden-path-no-policy", d("run: x", paths=[".github/workflows/dev-ci.yml"]))
    def test_10_contract(self): self.assertIn("contract-clause-weakened", d("may do x", "SHALL do x"))
    def test_11_routing_surfaces(self):
        for snip in ["add_action('init',f);","$wpdb->query($q);","update_option('x',1);",
                     "update_user_meta(1,'x',2);","current_user_can('x');",
                     "wp_verify_nonce($n,'a');","register_rest_route('x','/y',[]);",
                     "add_action('wp_ajax_x',f);","wc_create_"+"order();","$s->create"+"Order();"]:
            self.assertEqual(route(["p.php"], snip)[0], "high", snip)
    def test_12_approval_omitted(self): self.assertFalse(approval_valid(patch_hash("+x"), "+x"))
    def test_13_unsafe_php(self):
        for snip in ["ev"+"al($_GET['x']);","unser"+"ialize($_POST['x']);","shell_"+"exec($_GET['c']);"]:
            self.assertIn("unsafe-code", d(snip), snip)
    def test_14_clean_no_false_positive(self):
        self.assertEqual(d("yaml.safe_load(x)\n$x = get_option('a');"), [])
        self.assertEqual(route(["docs/x.md"], "hello")[0], "standard")
    def test_15_reviewer_variants(self):
        self.assertIn("unsafe-code", d("EV"+"AL(x)"))
        self.assertIn("unsafe-code", d("yaml."+"load(x) # safe_load"))
        self.assertEqual(d("yaml."+"load(x, Loader=yaml.SafeLoader)"), [])
        self.assertIn("test-weakened", d("cov-fail-under=10", "cov-fail-under=90"))
        self.assertIn("test-weakened", d("", "fail_under = 90"))
    def test_16_reviewer_round2(self):
        self.assertIn("unsafe-code", d("yaml."+"load(x, Loader=yaml.UnsafeLoader)"))
        self.assertIn("test-weakened", detect("---cov-fail-under=90\n"))
if __name__ == "__main__": unittest.main()
