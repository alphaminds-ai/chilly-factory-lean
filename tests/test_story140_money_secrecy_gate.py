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

BYPASS = {
 "safe-wrapper-beside-raw": ("wp-content/plugins/x/rest.php",
  "<?php wp_send_json(array('cost'=>$wholesale_cost,'n'=>count($items)));"),
 "empty-ternary-raw": ("wp-content/plugins/x/rest.php",
  "<?php echo empty($api_key) ? '' : $api_key;"),
 "array-element": ("wp-content/plugins/x/rest.php",
  "<?php $out['x'] = $wholesale_cost; wp_send_json($out);"),
 "property": ("wp-content/plugins/x/rest.php",
  "<?php $o->x = $activation_code; echo $o->x;"),
 "foreach": ("wp-content/plugins/x/rest.php",
  "<?php foreach ($supplier_rows as $row) { wp_send_json($row); }"),
 "list": ("wp-content/plugins/x/rest.php",
  "<?php list($a) = array($wholesale_cost); echo $a;"),
 "superglobal": ("wp-content/plugins/x/rest.php",
  "<?php $_SESSION['k'] = $api_key; echo $_SESSION['k'];"),
 "var-dump": ("wp-content/plugins/x/a.php", "<?php var_dump($api_key);"),
 "die": ("wp-content/plugins/x/a.php", "<?php die($activation_code);"),
 "exception": ("wp-content/plugins/x/a.php",
  "<?php throw new Exception($api_key);"),
 "mail": ("wp-content/plugins/x/a.php",
  "<?php wp_mail($to, 'x', $activation_code);"),
 "user-email": ("wp-content/plugins/x/rest.php",
  "<?php return array('e' => $user->email);"),
 "whole-payload": ("wp-content/plugins/x/rest.php",
  "<?php $supplier_response = supplier_fetch(); wp_send_json($supplier_response);"),
 "js-dom": ("wp-content/plugins/x/app.js",
  "el.innerHTML = plan.wholesale_cost;"),
 "whole-plan": ("wp-content/plugins/x/rest.php",
  "<?php wp_send_json($plan);"),
 "whole-order-log": ("wp-content/plugins/x/a.php",
  "<?php error_log(json_encode($order));"),
 "whole-user": ("wp-content/plugins/x/rest.php",
  "<?php wp_send_json($user);"),
 "keyless-meta": ("wp-content/plugins/x/rest.php",
  "<?php wp_send_json(get_post_meta($id));"),
 "bare-return": ("wp-content/plugins/x/rest.php",
  "<?php return $supplier_response;"),
 "whole-current-user": ("wp-content/plugins/x/rest.php",
  "<?php wp_send_json($current_user);"),
 "whole-plan-data": ("wp-content/plugins/x/rest.php",
  "<?php wp_send_json($plan_data);"),
 "whole-alias": ("wp-content/plugins/x/rest.php",
  "<?php $v = $plan; wp_send_json($v);"),
 "keyless-meta-expr": ("wp-content/plugins/x/rest.php",
  "<?php wp_send_json(get_post_meta($post->ID));"),
 "keyless-meta-assign": ("wp-content/plugins/x/rest.php",
  "<?php $v = get_user_meta(get_current_user_id()); wp_send_json($v);"),
 "interpolated-log": ("wp-content/plugins/x/a.php",
  '<?php error_log("cost $supplier_cost > 10");'),
 "interpolated-echo": ("wp-content/plugins/x/a.php",
  '<?php echo "$api_key === $x";'),
 "interp-property": ("wp-content/plugins/x/a.php",
  '<?php error_log("cost {$o->supplier_cost}");'),
 "interp-brace": ("wp-content/plugins/x/a.php",
  '<?php echo "key ${api_key}";'),
 "dq-sensitive-key": ("wp-content/plugins/x/rest.php",
  '<?php wp_send_json(array("supplier_cost" => $retail_price));'),
 "outbound-http": ("wp-content/plugins/x/a.php",
  "<?php wp_remote_post($url, array('body' => $supplier_cost));"),
}
SAFE_VAR = {
 "safe-field": ("wp-content/plugins/x/rest.php",
  "<?php wp_send_json(array('name' => $plan['name'],"
  " 'price' => $plan['retail_price'], 'id' => $user->ID));"),
 "scalar-vars": ("wp-content/plugins/x/rest.php",
  "<?php wp_send_json(array('a'=>$order_id,'b'=>$plan_id,'c'=>$user_id,"
  "'d'=>$product_name,'e'=>$supplier_name,'f'=>$order_status,'g'=>$order_number,'h'=>$plan_price,'i'=>$order_total,'j'=>$order_currency,'k'=>$plan_days,'l'=>$product_sku,'m'=>$user_role,'n'=>$customer_country,'o'=>$selected_price,'p'=>$selected_plan_price,'q'=>$selected_currency));"),
 "title-accessor": ("wp-content/plugins/x/a.php",
  "<?php echo esc_html(get_the_title($product));"),
 "keyed-meta": ("wp-content/plugins/x/rest.php",
  "<?php wp_send_json(array('n' => get_post_meta($id, 'name', true)));"),
 "safe-method": ("wp-content/plugins/x/rest.php",
  "<?php wp_send_json(array('id' => $order->get_id()));"),
 "boolean-var": ("wp-content/plugins/x/s.php",
  "<?php $has = '' !== $api_key; echo $has ? 'set' : 'unset';"),
 "hash-var": ("wp-content/plugins/x/s.php",
  "<?php $h = hash('sha256', $api_key); echo $h;"),
 "redact-var": ("wp-content/plugins/x/s.php",
  "<?php $r = redact($wholesale_cost); echo $r;"),
}


class Story140(unittest.TestCase):
    def test_bad_fixtures_fail(self):
        for name, (path, text) in BAD.items():
            with self.subTest(name=name):
                self.assertTrue(gate.scan_text(path, text), name)

    def test_bypass_fixtures_fail(self):
        for name, (path, text) in BYPASS.items():
            with self.subTest(name=name):
                self.assertTrue(gate.scan_text(path, text), name)
    def test_safe_variable_fixtures_pass(self):
        for name, (path, text) in SAFE_VAR.items():
            with self.subTest(name=name):
                self.assertEqual([], gate.scan_text(path, text), name)
    def test_cross_file_generic_taint(self):
        files = {"wp-content/plugins/x/a.php":
                 "<?php $v = $plan['wholesale_cost'];",
                 "wp-content/plugins/x/rest.php":
                 "<?php wp_send_json(array('p' => $v));"}
        ok, _, _, hits = gate.check(list(files), files,
                                    labels=("policy-approved",))
        self.assertFalse(ok); self.assertTrue(hits)
    def test_cross_file_two_hop_any_order(self):
        files = {"wp-content/plugins/x/rest.php":
                 "<?php wp_send_json(array('p' => $w));",
                 "wp-content/plugins/x/y-mid.php": "<?php $w = $v;",
                 "wp-content/plugins/x/z-source.php":
                 "<?php $v = $plan['wholesale_cost'];"}
        ok, _, _, hits = gate.check(list(files), files,
                                    labels=("policy-approved",))
        self.assertFalse(ok); self.assertTrue(hits)
    def test_cross_file_safe_and_multiline(self):
        safe = {"wp-content/plugins/x/a.php":
                "<?php $v = hash('sha256', $api_key);",
                "wp-content/plugins/x/rest.php":
                "<?php wp_send_json(array('p' => $v));"}
        ok, _, _, hits = gate.check(list(safe), safe,
                                    labels=("policy-approved",))
        self.assertTrue(ok, hits)
        cmpf = {"wp-content/plugins/x/a.php":
                "<?php if ($v === $supplier_cost) { $x = 1; }",
                "wp-content/plugins/x/rest.php":
                "<?php wp_send_json(array('p' => $v));"}
        ok, _, _, hits = gate.check(list(cmpf), cmpf,
                                    labels=("policy-approved",))
        self.assertTrue(ok, hits)
        bad = {"wp-content/plugins/x/rest.php":
               "<?php wp_send_json(array('p' => $v));",
               "wp-content/plugins/x/z.php":
               "<?php $v =\n $plan['wholesale_cost'];"}
        ok, _, _, hits = gate.check(list(bad), bad,
                                    labels=("policy-approved",))
        self.assertFalse(ok); self.assertTrue(hits)
    def test_container_comparison_not_taint(self):
        files = {"wp-content/plugins/x/a.php":
                 "<?php if ($out['x'] === $supplier_cost) { $y = 1; }",
                 "wp-content/plugins/x/rest.php":
                 "<?php wp_send_json($out);"}
        ok, _, _, hits = gate.check(list(files), files,
                                    labels=("policy-approved",))
        self.assertTrue(ok, hits)
        files2 = {"wp-content/plugins/x/a.php":
                  "<?php $v = ($x === $supplier_cost);",
                  "wp-content/plugins/x/rest.php":
                  "<?php wp_send_json(array('p' => $v));"}
        ok, _, _, hits = gate.check(list(files2), files2,
                                    labels=("policy-approved",))
        self.assertTrue(ok, hits)
    def test_boolean_comparison_rhs(self):
        for rhs in ("$x === $supplier_cost", "$supplier_cost > 10",
                    "($supplier_cost === null)",
                    "$x === $supplier_cost ? 'a' : 'b'",
                    "$order->get_total() > $supplier_cost",
                    "$supplier_cost * 1.2 < $retail_price",
                    "count($items) > $supplier_cost",
                    "$supplier_cost > MAX_COST",
                    "($order->get_total() - $supplier_cost) > 0",
                    "$supplier_cost > -1", "$supplier_cost > .5"):
            files = {"wp-content/plugins/x/a.php": f"<?php $v = {rhs};",
                     "wp-content/plugins/x/rest.php":
                     "<?php wp_send_json(array('p' => $v));"}
            ok, _, _, hits = gate.check(list(files), files,
                                        labels=("policy-approved",))
            self.assertTrue(ok, (rhs, hits))
        same = {"wp-content/plugins/x/rest.php":
                "<?php $out['m'] = ($x === $supplier_cost);"
                " wp_send_json($out);"}
        ok, _, _, hits = gate.check(list(same), same,
                                    labels=("policy-approved",))
        self.assertTrue(ok, hits)
    def test_high_risk_content_tame_path(self):
        ok, tier, _, _ = gate.check(["wp-content/plugins/x/helper.php"],
            {"wp-content/plugins/x/helper.php": "<?php process_refund($id);"})
        self.assertEqual(("high", False), (tier, ok))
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
