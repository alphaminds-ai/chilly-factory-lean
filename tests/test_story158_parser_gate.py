"""Story 158 (issue 239): parser/AST money and secrecy gate fixtures.

Every repair13 verdict class and every earlier Story 140 class, bad
fixtures must fail the gate and safe fixtures must pass, same-file
and cross-file. Fixtures are synthetic; no real cost or key values.
"""
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
GATE = ROOT / "scripts" / "factory" / "parser_gate.mjs"


def run_gate(files, extra=()):
    with tempfile.TemporaryDirectory() as tmp:
        for name, code in files.items():
            p = Path(tmp) / name
            p.parent.mkdir(parents=True, exist_ok=True)
            p.write_text(code)
        changed = ",".join(str(Path(tmp) / n) for n in files)
        proc = subprocess.run(
            ["node", str(GATE), "--changed", changed, *extra, tmp],
            capture_output=True, text=True, cwd=ROOT)
        return proc.returncode, proc.stdout + proc.stderr


class BadPhp(unittest.TestCase):
    def assertBad(self, files, rule="secrecy-leak"):
        rc, out = run_gate(files)
        self.assertEqual(rc, 1, out)
        self.assertIn(rule, out)

    def test_cookie_phpsessid_echo(self):
        self.assertBad({"a.php": "<?php echo $_COOKIE['PHPSESSID'];"})

    def test_cookie_wordpress_logged_in_echo(self):
        self.assertBad({"a.php": "<?php echo $_COOKIE['wordpress_logged_in_' . $h];"})

    def test_server_php_auth_echo(self):
        self.assertBad({"a.php": "<?php echo $_SERVER['PHP_AUTH_PW'];"})

    def test_bareword_interpolation_log(self):
        self.assertBad({"a.php": '<?php error_log("cost $plan[supplier_cost]");'})

    def test_curly_interpolation_echo(self):
        self.assertBad({"a.php": '<?php $c = $plan["supplier_cost"]; echo "x {$c}";'})

    def test_assignment_in_comparison_cross_file(self):
        self.assertBad({
            "a.php": "<?php if (($x = $plan['supplier_cost']) == 5) { echo 'ok'; }",
            "b.php": "<?php echo $x;",
        })

    def test_enabling_by_deletion_name_sharing_condition(self):
        # Guard deleted, mere condition sharing a name token remains.
        self.assertBad({"a.php": "<?php $manage_options = true;"
                                 " if ($manage_options) { echo $supplier_cost; }"})
        self.assertBad({"a.php": "<?php if ($is_admin_view) { echo $supplier_cost; }"})
        # Capability check without exit does not dominate the sink.
        self.assertBad({"a.php": "<?php if (!current_user_can('manage_options'))"
                                 " { echo 'no'; } echo $supplier_cost;"})

    def test_concat_callback(self):
        self.assertBad({"a.php": "<?php class C { public static function cb($v)"
                                 " { echo $v; } }"
                                 " call_user_func('C' . '::cb', $supplier_cost);"})

    def test_string_callback(self):
        self.assertBad({"a.php": "<?php class C { public static function cb($v)"
                                 " { echo $v; } }"
                                 " call_user_func('C::cb', $supplier_cost);"})

    def test_cross_file_variable_held_callback(self):
        self.assertBad({
            "a.php": "<?php class C { public static function cb($v) { echo $v; } }"
                     " $cb = 'C' . '::cb';",
            "b.php": "<?php $cb($supplier_cost);",
        })

    def test_cross_file_function_return_and_sink_param(self):
        self.assertBad({
            "a.php": "<?php function get_it() { return $plan['supplier_cost']; }",
            "b.php": "<?php echo get_it();",
        })
        self.assertBad({
            "a.php": "<?php function show_it($v) { echo $v; }",
            "b.php": "<?php show_it($plan['supplier_cost']);",
        })

    def test_sinks(self):
        for code in [
            "<?php wp_mail('a@example.test', 's', $supplier_cost);",
            "<?php wp_send_json(array('c' => $supplier_cost));",
            "<?php print $api_key;",
            "<?php printf('%s', $api_key);",
            "<?php var_dump($api_key);",
            "<?php header('X-Debug: ' . $api_key);",
            "<?php $log->error($api_key);",
            "<?php $r = new WP_REST_Response($supplier_cost);",
            "<?php echo get_option('supplier_api_key');",
            "<?php echo session_id();",
            "<?php echo $order->activation_code;",
            "<?php echo $esim->lpa;",
            "<?php [$a] = [$supplier_cost]; echo $a;",
            "<?php $a = $supplier_cost . ''; echo esc_html($a);",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.php": code})

    def test_parse_failure_fails_closed(self):
        self.assertBad({"a.php": "<?php function broken( {"}, "parse-failure")
        self.assertBad({"a.js": "const = ;"}, "parse-failure")

    def test_money_rules(self):
        self.assertBad({"a.php": "<?php $x = (float) $supplier_cost;"}, "float-money")
        self.assertBad({"a.php": "<?php $retail_price = $supplier_cost * 0.9;"},
                       "sell-below-buy")
        self.assertBad({"a.php": "<?php $p = array('supplier_cost' => 500,"
                                 " 'retail_price' => 400);"}, "sell-below-buy")
        self.assertBad({"a.php": "<?php function credit_wallet($wpdb, $amt) {"
                                 " $wpdb->query('UPDATE w SET balance_cents ="
                                 " balance_cents + %d'); }"},
                       "non-idempotent-money")


class BadJs(unittest.TestCase):
    def assertBad(self, files, rule="secrecy-leak"):
        rc, out = run_gate(files)
        self.assertEqual(rc, 1, out)
        self.assertIn(rule, out)

    def test_console_alias(self):
        self.assertBad({"a.js": "const c = console; c.table(supplierCost);"})
        self.assertBad({"a.js": "const { log } = console; log(apiKey);"})
        self.assertBad({"a.js": "console['warn'](plan.supplier_cost);"})
        self.assertBad({"a.js": "const c = console; const t = c.table;"
                                " t(plan.supplierCost);"})
        for method in ["log", "debug", "info", "warn", "error", "table",
                       "dir", "trace", "group", "count"]:
            with self.subTest(method=method):
                self.assertBad({"a.js": f"console.{method}(supplierCost);"})

    def test_dom_insertion_forms(self):
        for code in [
            "el.innerHTML = supplierCost;",
            "el['innerHTML'] = supplierCost;",
            "el.textContent = apiKey;",
            "$('#x').html(supplier_cost);",
            "$(el)['append'](plan.supplier_cost);",
            "document.write(apiKey);",
            "el.insertAdjacentHTML('beforeend', supplierCost);",
            "alert(document.cookie);",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.js": code})

    def test_destructuring_and_template(self):
        self.assertBad({"a.js": "const { supplier_cost } = plan;"
                                " console.log(`c ${supplier_cost}`);"})
        self.assertBad({"a.js": "const { x } = plan.supplier_cost;"
                                " console.log('c' + x);"})

    def test_cross_file_sink_param(self):
        self.assertBad({
            "a.js": "function showIt(v) { console.log(v); }",
            "b.js": "showIt(plan.supplier_cost);",
        })


class Safe(unittest.TestCase):
    def assertSafe(self, files, extra=()):
        rc, out = run_gate(files, extra)
        self.assertEqual(rc, 0, out)
        self.assertIn("PASS", out)

    def test_safe_dom_and_retail(self):
        self.assertSafe({"a.js": "$('#x').html('hello');"})
        self.assertSafe({"a.js": "$(el).html(plan.retail_price);"})
        self.assertSafe({"a.js": "console.log(plan.retailPrice);"
                                 " el.textContent = plan.retail_price;"})
        self.assertSafe({"a.php": "<?php echo $plan['retail_price'];"
                                  " echo esc_html($plan['name']);"})

    def test_doubly_parenthesised_comparison_with_call(self):
        self.assertSafe({"a.php": "<?php if ((get_retail_price()) == 5)"
                                  " { echo 'ok'; }"})
        self.assertSafe({"a.php": "<?php if ((($x = get_retail_price())) == 5)"
                                  " { echo $x; }"})

    def test_non_sensitive_double_quoted_literal(self):
        self.assertSafe({"a.php": '<?php $mode = "live";'
                                  ' if ($mode == "live") { echo "live"; }'})
        self.assertSafe({"a.js": 'const mode = "live";'
                                 ' if (mode === "live") console.log("live");'})

    def test_dominating_capability_guard(self):
        self.assertSafe({"a.php": "<?php if (!current_user_can('manage_options'))"
                                  " { exit; } echo $supplier_cost;"})
        self.assertSafe({"a.php": "<?php if (current_user_can('manage_options'))"
                                  " { echo $supplier_cost; }"})
        self.assertSafe({"a.php": "<?php function admin_view() {"
                                  " if (!current_user_can('manage_options'))"
                                  " { return; } echo $supplier_cost; }"})

    def test_boolean_and_hash_declassify(self):
        self.assertSafe({"a.php": "<?php $key_set = '' !== get_option('x_api_key');"
                                  " echo $key_set ? 'set' : 'not set';"})
        self.assertSafe({"a.php": "<?php echo hash_hmac('sha256', $body, $secret);"})

    def test_idempotent_credit_and_policy_path(self):
        self.assertSafe({"a.php": "<?php function credit_wallet($wpdb, $amt,"
                                  " $idempotency_key) { $wpdb->query("
                                  "'UPDATE w SET balance_cents = balance_cents"
                                  " + %d'); }"})
        rc, out = run_gate({"wallet.php": "<?php echo 'ok';"})
        self.assertEqual(rc, 1, out)
        self.assertIn("money-path-needs-policy", out)
        self.assertSafe({"wallet.php": "<?php echo 'ok';"},
                        extra=("--policy-approved",))

    def test_main_tree_passes(self):
        proc = subprocess.run(["node", str(GATE)], capture_output=True,
                              text=True, cwd=ROOT)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)


if __name__ == "__main__":
    unittest.main()
