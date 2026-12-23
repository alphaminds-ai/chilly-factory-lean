"""Story 140: bad fixtures must prove the money/secrecy gate fails."""
import pathlib, sys, unittest
R = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(R / "scripts/factory"))
import money_secrecy_gate as gate

BAD = {
    "public-response": (
        "wp-content/plugins/x/rest.php",
        "<?php $wholesale_cost = get_post_meta($id, '_wholesale_cost', true);\n"
        "wp_send_json(array('price' => $wholesale_cost));"),
    "language-model-tool": (
        "wp-content/plugins/chilly-chatbot/tools.php",
        "<?php $row = array('supplier_cost' => $cost);\n"
        "return array('tool_result' => $row);"),
    "log": (
        "wp-content/plugins/x/sync.php",
        "<?php $secret = constant('ESIMACCESS_SECRET_KEY');\n"
        "$debug = $secret;\nerror_log('sync ' . $debug);"),
    "screen": (
        "wp-content/themes/chilly-vanilla/templates/account.php",
        "<?php $activation_code = $order->activation_code;\n"
        "echo esc_html($activation_code);"),
    "personal-data": (
        "wp-content/plugins/x/rest.php",
        "<?php $customer_email = $user->user_email;\n"
        "return array('email' => $customer_email);"),
    "taint-chain": (
        "wp-content/plugins/x/rest.php",
        "<?php $a = $plan['buy_price'];\n$b = $a;\n$c = $b;\n"
        "wp_send_json(array('p' => $c));"),
    "multiline-array": (
        "wp-content/plugins/x/rest.php",
        "<?php wp_send_json(array(\n  'retail' => 10,\n"
        "  'wholesale_cost' => $plan['wholesale_cost'],\n));"),
}
GOOD = {
    "retail-only": (
        "wp-content/plugins/x/rest.php",
        "<?php $retail_price = 10;\nwp_send_json(array('price' => $retail_price));"),
    "key-presence-boolean": (
        "wp-content/plugins/x/settings.php",
        "<?php $api_key = get_option('k');\n"
        "echo esc_html('' !== $api_key ? 'set' : 'unset');"),
    "prose-warning": (
        "wp-content/themes/chilly-vanilla/templates/help.php",
        "<?php echo '<p>Do not send ICCID or passwords.</p>';"),
    "reassigned-clean": (
        "wp-content/plugins/x/rest.php",
        "<?php $v = $plan['wholesale_cost'];\n$v = 'redacted';\n"
        "wp_send_json(array('v' => $v));"),
}


class Story140(unittest.TestCase):
    def test_bad_fixtures_fail(self):
        for name, (path, text) in BAD.items():
            with self.subTest(name=name):
                self.assertTrue(gate.scan_text(path, text), name)

    def test_good_fixtures_pass(self):
        for name, (path, text) in GOOD.items():
            with self.subTest(name=name):
                self.assertEqual([], gate.scan_text(path, text), name)

    def test_high_risk_paths_block_without_policy_label(self):
        for path in ("wp-content/plugins/x/ledger.php",
                     "wp-content/plugins/x/supplier-adapter.php",
                     "wp-content/plugins/x/checkout.php",
                     "db/schema.sql", "x/payout.php", "x/refund.php",
                     "x/wallet.php", "x/provisioning.php",
                     ".github/workflows/ci.yml"):
            with self.subTest(path=path):
                ok, tier, _, _ = gate.check([path], {path: "<?php $x = 1;"})
                self.assertEqual("high", tier)
                self.assertFalse(ok)
                ok, _, _, _ = gate.check([path], {path: "<?php $x = 1;"},
                                         labels=("policy-approved",))
                self.assertTrue(ok)

    def test_standard_change_passes_without_label(self):
        path = "wp-content/themes/chilly-vanilla/assets/components.css"
        ok, tier, _, hits = gate.check([path], {path: ".a{color:red}"})
        self.assertEqual(("standard", True, []), (tier, ok, hits))

    def test_workflow_wires_gate_with_pinned_actions(self):
        ci = (R / ".github/workflows/ci.yml").read_text()
        self.assertIn("money_secrecy_gate.py", ci)
        deploy = (R / ".github/workflows/staging-deploy.yml").read_text()
        self.assertIn("money_secrecy_gate.py", deploy)
        for wf in (ci, deploy):
            for line in wf.splitlines():
                if "uses:" in line:
                    self.assertRegex(line, r"@[0-9a-f]{40}\b")

    def test_story_contract_saved(self):
        story = (R / "stories/STORY-140-ci-money-secrecy-gate.md").read_text()
        self.assertIn("Story 140", story)
        self.assertIn("Ask Check Decide Save Pick", story)


if __name__ == "__main__":
    unittest.main()
