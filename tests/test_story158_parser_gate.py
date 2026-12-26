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
                                  " $idempotency_key) { $claimed = $wpdb->query("
                                  "'INSERT IGNORE INTO claims (idempotency_key)"
                                  " VALUES (%s)'); if (1 !== $claimed) { return; }"
                                  " $wpdb->query("
                                  "'UPDATE w SET balance_cents = balance_cents"
                                  " + %d'); }"})
        rc, out = run_gate({"wallet.php": "<?php echo 'ok';"})
        self.assertEqual(rc, 1, out)
        self.assertIn("money-path-needs-policy", out)
        self.assertSafe({"wallet.php": "<?php echo 'ok';"},
                        extra=("--policy-approved",))

    def test_main_tree_full_scan_judges_every_function(self):
        # Repair3: chilly_db_proof() now claims each debit with a
        # dominating executed idempotency insert inside the same
        # transaction, so the full local scan is clean. No name
        # exemption: the proof function is judged like any other.
        proc = subprocess.run(["node", str(GATE)], capture_output=True,
                              text=True, cwd=ROOT)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertIn("PASS", proc.stdout)
        self.assertNotIn("[non-idempotent-money]", proc.stdout)
        self.assertNotIn("[secrecy-leak]", proc.stdout)

class Repair1Bad(unittest.TestCase):
    def assertBad(self, files, rule="secrecy-leak", extra=()):
        rc, out = run_gate(files, extra)
        self.assertEqual(rc, 1, out)
        self.assertIn(rule, out)

    def test_whole_superglobals_and_aliases(self):
        for code in [
            "<?php print_r($_COOKIE);",
            "<?php var_dump($_SERVER);",
            "<?php wp_send_json($_COOKIE);",
            "<?php $s = $_SERVER; echo $s['PHP_AUTH_PW'];",
            "<?php echo $_SESSION['x'];",
            "<?php echo $_ENV['SUPPLIER_KEY'];",
            "<?php echo $_SERVER['AUTHORIZATION'];",
            "<?php echo $_GET['token'];",
            "<?php echo wp_create_nonce('x');",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.php": code})

    def test_weak_capability_never_excuses(self):
        self.assertBad({"a.php": "<?php if (current_user_can('read'))"
                                 " { echo $supplier_cost; }"})
        self.assertBad({"a.php": "<?php if (!current_user_can('edit_posts'))"
                                 " { exit; } echo $supplier_cost;"})

    def test_branch_join_keeps_taint(self):
        self.assertBad({"a.php": "<?php $x = $supplier_cost;"
                                 " if ($c) { $x = 'clean'; } echo $x;"})
        self.assertBad({"a.js": "let x = supplierCost;"
                                " if (c) { x = 'clean'; } console.log(x);"})
        self.assertBad({"a.php": "<?php $a = array('k' => $supplier_cost);"
                                 " if ($c) { $a['k'] = 'clean'; }"
                                 " echo $a['k'];"})

    def test_closures_and_callbacks(self):
        for files in [
            {"a.php": "<?php $f = function() { echo $supplier_cost; }; $f();"},
            {"a.php": "<?php $f = fn() => $supplier_cost; echo $f();"},
            {"a.php": "<?php $c = $supplier_cost;"
                      " $f = function() use ($c) { echo $c; }; $f();"},
            {"a.php": "<?php (function() { echo $supplier_cost; })();"},
            {"a.php": "<?php add_action('init', function() {"
                      " echo $supplier_cost; });"},
            {"a.php": "<?php array_map(function($v) { echo $v; },"
                      " array($supplier_cost));"},
            {"a.js": "const f = () => console.log(supplierCost); f();"},
            {"a.js": "(() => console.log(supplierCost))();"},
            {"a.js": "[supplierCost].forEach((v) => console.log(v));"},
            {"a.js": "[supplierCost].map((v) => console.log(v));"},
            {"a.js": "Promise.resolve(supplierCost).then((v) => console.log(v));"},
            {"a.js": "setTimeout(() => console.log(supplierCost), 1);"},
            {"a.php": "<?php call_user_func('error_log', $supplier_cost);"},
            {"a.php": "<?php $f = 'printf'; $f($supplier_cost);"},
            {"a.js": "let log; log = console.log; log(apiKey);"},
            {"a.js": "const log = console.log.bind(console); log(apiKey);"},
        ]:
            with self.subTest(files=files):
                self.assertBad(files)

    def test_deep_reverse_chain(self):
        php = ["<?php function f8($v) { echo $v; }"]
        for i in range(7, 0, -1):
            php.append(f"function f{i}($v) {{ f{i+1}($v); }}")
        php.append("f1($supplier_cost);")
        self.assertBad({"a.php": " ".join(php)})
        js = ["function g8(v) { console.log(v); }"]
        for i in range(7, 0, -1):
            js.append(f"function g{i}(v) {{ g{i+1}(v); }}")
        js.append("g1(supplierCost);")
        self.assertBad({"a.js": " ".join(js)})

    def test_collisions_namespaces_globals_imports(self):
        self.assertBad({
            "a.php": "<?php class A { public function show($v) { echo $v; } }"
                     " class B { public function show($v) { echo 'ok'; } }",
            "b.php": "<?php $b->show($supplier_cost);",
        })
        self.assertBad({"a.php": "<?php namespace X;"
                                 " function show($v) { echo $v; }"
                                 " \\X\\show($supplier_cost);"})
        self.assertBad({
            "b.php": "<?php echo $shared_cost;",
            "a.php": "<?php $shared_cost = $plan['supplier_cost'];",
        })
        self.assertBad({"a.php": "<?php $x = $supplier_cost;"
                                 " function show() { global $x; echo $x; }"
                                 " show();"})
        self.assertBad({
            "a.js": "export const held = plan.supplier_cost;",
            "b.js": "import { held } from './a.js'; console.log(held);",
        })

    def test_more_sinks(self):
        for code in [
            "<?php mail('a@example.test', 's', $supplier_cost);",
            "<?php $log->emergency($api_key);",
            "<?php $log->notice($api_key);",
            "<?php setcookie('x', $api_key);",
            "<?php fwrite(STDERR, $api_key);",
            "<?php fprintf(STDERR, '%s', $api_key);",
            "<?php echo var_export($api_key);",
            "<?php throw new Exception($api_key);",
            "<?php $m->Body = $supplier_cost; $m->send();",
            "<?php rest_ensure_response($supplier_cost);",
            "<?php tool_output($supplier_cost);",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.php": code})
        self.assertBad({"a.php": "<?php function rest_cb() {"
                                 " return $supplier_cost; }"
                                 " register_rest_route('x/v1', '/y', array("
                                 "'callback' => 'rest_cb')); "})
        for code in [
            "logger.info(apiKey);",
            "winston.error(apiKey);",
            "res.json({ c: supplierCost });",
            "res.send(supplierCost);",
            "el.appendChild(document.createTextNode(supplierCost));",
            "el.replaceChildren(supplierCost);",
            "el.insertAdjacentText('beforeend', supplierCost);",
            "el.setAttribute('title', supplierCost);",
            "el.dataset.cost = supplierCost;",
            "location.href = supplierCost;",
            "window.alert(apiKey);",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.js": code})

    def test_more_sources_and_storage(self):
        for field in ["purchase_cost", "unit_cost", "vendor_cost",
                      "cost_cents", "provider_price", "access_key",
                      "refresh_token", "customer_email", "customer_phone",
                      "billing_address", "qr_payload", "matching_id", "iccid"]:
            with self.subTest(field=field):
                self.assertBad({"a.php": f"<?php echo $plan['{field}'];"})
        self.assertBad({"a.js": "console.log(localStorage.getItem('token'));"})
        self.assertBad({"a.php": "<?php class C { public static $v; }"
                                 " C::$v = $supplier_cost; echo C::$v;"})
        self.assertBad({"a.php": "<?php ['supplier_cost' => $x] = $plan;"
                                 " echo $x;"})
        self.assertBad({"a.php": "<?php list($x) = array($supplier_cost);"
                                 " echo $x;"})
        self.assertBad({"a.php": "<?php extract($plan); echo $supplier_cost;"})
        self.assertBad({"a.php": "<?php function fill(&$out) {"
                                 " $out = $supplier_cost; }"
                                 " fill($x); echo $x;"})
        self.assertBad({"a.php": "<?php function put($o) {"
                                 " $o->held = $supplier_cost; }"
                                 " put($o); echo $o->held;"})
        self.assertBad({"a.js": "function put(o) { o.held = supplierCost; }"
                                " const o = {}; put(o); console.log(o.held);"})

    def test_money_repair(self):
        for code, rule in [
            ("<?php $amount_cents = $x * 1.5;", "float-money"),
            ("<?php $amount_cents = round($x) / 2;", "float-money"),
            ("<?php $amount_cents = round($x * 100);", "float-money"),
            ("<?php $p = array('cost_cents' => 500,"
             " 'price_cents' => 400);", "sell-below-buy"),
            ("<?php $amount_cents = floatval($x);", "float-money"),
            ("<?php $amount_cents = (float) $x;", "float-money"),
            ("<?php $retail_price = $supplier_cost / 2;", "sell-below-buy"),
            ("<?php $retail_price = $supplier_cost - 100;", "sell-below-buy"),
            ("<?php $retail_price = $supplier_cost * $k;", "sell-below-buy"),
            ("<?php $retail_price = $supplier_cost * 0.9 + 5;", "sell-below-buy"),
            ("<?php function top_up($wpdb) { $wpdb->query("
             "'UPDATE w SET balance_cents = balance_cents + 1'); }",
             "non-idempotent-money"),
            ("<?php function adjust($pdo, $idempotency_key) { $pdo->exec("
             "'UPDATE w SET balance_cents = balance_cents + 1'); }",
             "non-idempotent-money"),
            ("<?php function apply_wallet_topup($db) { mysqli_query($db,"
             " 'UPDATE w SET balance_cents = balance_cents + 1'); }",
             "non-idempotent-money"),
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.php": code}, rule)
        self.assertBad({"a.js": "const amountCents = Number(x);"
                                " const total_cents = parseFloat(y);"},
                       "float-money")

    def test_changed_malformed_and_unscanned(self):
        rc, out = run_gate({"a.php": "<?php echo 'ok';"}, extra=())
        self.assertEqual(rc, 0, out)
        # Empty --changed must fail, not PASS (direct CLI).
        import subprocess as sp
        proc = sp.run(["node", str(GATE), "--changed", "", "wp-content"],
                      capture_output=True, text=True, cwd=ROOT)
        self.assertEqual(proc.returncode, 1, proc.stdout)
        self.assertIn("changed-malformed", proc.stdout)
        # Changed executable under vendor/ is unscanned and fails.
        self.assertBad({"vendor/leak.php": "<?php echo $supplier_cost;"},
                       "unscanned-executable")
        # Neutral-key extract still carries the value.
        self.assertBad({"a.php": "<?php $a = array('held' => $supplier_cost);"
                                 " extract($a); echo $held;"})
        # Quoted changed entry fails closed, never suppresses.
        proc = sp.run(["node", str(GATE), "--changed", '"a,b.php"',
                       "wp-content"], capture_output=True, text=True, cwd=ROOT)
        self.assertEqual(proc.returncode, 1, proc.stdout)
        self.assertIn("changed-malformed", proc.stdout)
        # Root-level leak file is scanned.
        self.assertBad({"leak.php": "<?php echo $supplier_cost;"})
        self.assertBad({"leak.inc": "<?php echo $supplier_cost;"})
        self.assertBad({"leak.jsx": "console.log(supplierCost);"})

    def test_money_path_broadened(self):
        for name in ["balance.php", "billing.json", "money.yaml",
                     "credit.xml", "debit.sh", "price.py", "cost.php",
                     "margin.php", "topup.php", "funds.php",
                     "package.json", "package-lock.json"]:
            with self.subTest(name=name):
                self.assertBad({name: "<?php echo 'ok';" if name.endswith(".php")
                                else "{}"}, "money-path-needs-policy")


class Repair1Safe(unittest.TestCase):
    def assertSafe(self, files, extra=()):
        rc, out = run_gate(files, extra)
        self.assertEqual(rc, 0, out)

    def test_guard_forms(self):
        self.assertSafe({"a.php": "<?php if (!current_user_can('manage_options'))"
                                  " { exit; } else { echo $supplier_cost; }"})
        self.assertSafe({"a.php": "<?php $x = current_user_can('manage_options')"
                                  " ? $supplier_cost : ''; echo $x;"})
        self.assertSafe({"a.php": "<?php function show() {"
                                  " echo $supplier_cost; }"
                                  " if (current_user_can('manage_options'))"
                                  " { show(); }"})

    def test_retail_precision_aliasing(self):
        self.assertSafe({"a.php": "<?php $a = array('retail_price' => 500,"
                                  " 'supplier_cost' => 300);"
                                  " $r = $a['retail_price']; echo $r;"})
        self.assertSafe({"a.js": "const { retail_price } = plan;"
                                 " console.log(retail_price);"})
        self.assertSafe({"a.js": "const p = plan;"
                                 " console.log(p.retail_price);"})
        self.assertSafe({"a.php": "<?php $retail_price = $supplier_cost * 2;"
                                  " echo $retail_price;"})
        self.assertSafe({"a.php": "<?php $cents = (int) round((float) $price * 100);"
                                  " echo $cents;"})

    def test_branch_join_both_clean(self):
        self.assertSafe({"a.php": "<?php $x = $supplier_cost;"
                                  " if ($c) { $x = 'a'; } else { $x = 'b'; }"
                                  " echo $x;"})


class Repair2Bad(unittest.TestCase):
    def assertBad(self, files, rule="secrecy-leak", extra=()):
        rc, out = run_gate(files, extra)
        self.assertEqual(rc, 1, out)
        self.assertIn(rule, out)

    def test_branch_joins_and_identity(self):
        for code in [
            "<?php $x = $supplier_cost; $c && ($x = 'clean'); echo $x;",
            "<?php $x = $supplier_cost; $c || ($x = 'clean'); echo $x;",
            "let x = supplierCost; c && (x = 'clean'); console.log(x);",
            "let x = supplierCost; switch (c) { case 1: x = 'clean'; break; }"
            " console.log(x);",
            "<?php switch ($c) { case 1: $x = 'clean'; break; }"
            " $x = $x ?? $supplier_cost; echo $supplier_cost;",
            "<?php $f = 'error_log'; if ($c) $f = 'strtolower';"
            " $f($supplier_cost);",
            "<?php class Leak { function run($v) { echo $v; } }"
            " class Safe { function run($v) { echo 'ok'; } }"
            " $o = new Leak; if ($c) $o = new Safe; $o->run($supplier_cost);",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code})

    def test_container_exported_generator_namespace(self):
        for files in [
            {"a.php": "<?php $a = [function($v) { echo $v; }];"
                      " $a[0]($supplier_cost);"},
            {"a.php": "<?php $o = new stdClass;"
                      " $o->f = function($v) { echo $v; };"
                      " $o->f($supplier_cost);"},
            {"a.js": "const o = { f: v => console.log(v) };"
                     " o.f(supplierCost);"},
            {"a.js": "const a = [v => console.log(v)]; a[0](supplierCost);"},
            {"a.js": "export const show = v => console.log(v);",
             "b.js": "import { show } from './a.js'; show(supplierCost);"},
            {"a.js": "export default v => console.log(v);",
             "b.js": "import show from './a.js'; show(supplierCost);"},
            {"a.php": "<?php function g() { yield $supplier_cost; }"
                      " foreach (g() as $v) echo $v;"},
            {"a.js": "function* g() { yield supplierCost; }"
                     " for (const v of g()) console.log(v);"},
            {"a.php": "<?php namespace X; function show($v) { echo $v; }"
                      " namespace Y; use function X\\show as display;"
                      " display($supplier_cost);"},
        ]:
            with self.subTest(files=files):
                self.assertBad(files)

    def test_closure_captures(self):
        for code in [
            "<?php function outer($v) { $f = function() use ($v)"
            " { echo $v; }; $f(); } outer($supplier_cost);",
            "<?php $x = 'clean'; $f = function() use (&$x) { echo $x; };"
            " $x = $supplier_cost; $f();",
            "<?php function make() { return function($v) { echo $v; }; }"
            " $f = make(); $f($supplier_cost);",
            "<?php function outer($v) { return function() use ($v)"
            " { echo $v; }; } $f = outer($supplier_cost); $f();",
            "function outer(v) { const f = () => console.log(v); f(); }"
            " outer(supplierCost);",
            "let x = 'clean'; const f = () => console.log(x);"
            " x = supplierCost; f();",
            "function make() { return v => console.log(v); }"
            " const f = make(); f(supplierCost);",
            "function outer(v) { return () => console.log(v); }"
            " const f = outer(supplierCost); f();",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code})

    def test_methods(self):
        for code in [
            "<?php $o = new class { function run($v) { echo $v; } };"
            " $o->run($supplier_cost);",
            "<?php trait T { function run($v) { echo $v; } }"
            " class C { use T; } $o = new C; $o->run($supplier_cost);",
            "<?php class C { function __construct($v) { echo $v; } }"
            " $o = new C($supplier_cost);",
            "const o = { run(v) { console.log(v); } }; o.run(supplierCost);",
            "class C { constructor(v) { console.log(v); } }"
            " new C(supplierCost);",
            "class C { get x() { return document.cookie; } }"
            " console.log(new C().x);",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code})

    def test_js_container_mutation(self):
        for code in [
            "const a = []; a.push(document.cookie); console.log(a);",
            "const o = {}; o.x = document.cookie;"
            " console.log(JSON.stringify(o));",
            "const a = []; a[0] = document.cookie; console.log(a);",
            "const o = {}; Object.assign(o, { x: document.cookie });"
            " console.log(o);",
            "Object.assign(el, { innerHTML: supplierCost });",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.js": code})

    def test_more_sources(self):
        for code in [
            "<?php echo get_post_meta(1, 'supplier_cost', true);",
            "<?php echo $GLOBALS['_COOKIE']['x'];",
            "<?php echo filter_input(INPUT_COOKIE, 'x');",
            "<?php $h = getallheaders(); echo $h['Authorization'];",
            "console.log(window.document.cookie);",
            "const d = document; console.log(d.cookie);",
            "<?php echo $plan['vendor_price'];",
            "<?php echo $o->billing_email;",
            "<?php echo $plan['qr_code'];",
            "<?php echo AUTH_SALT;",
            "<?php echo SECURE_AUTH_KEY;",
            "<?php echo $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];",
            "<?php echo $_SERVER['HTTP_X_AUTH'];",
            "<?php echo getenv('DB_PASS');",
            "<?php echo get_site_option('supplier_api_key');",
            "<?php echo get_transient('supplier_api_key');",
            "<?php preg_match('/x/', $supplier_cost, $m); echo $m[0];",
            "<?php parse_str($supplier_cost, $out); echo $out;",
            "<?php $a = compact('supplier_cost'); echo $a;",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code})

    def test_more_sinks(self):
        for code in [
            "const c = window.console; c.log(supplierCost);",
            "let log; ({ log } = console); log(supplierCost);",
            "console.log.call(console, supplierCost);",
            "console.log.apply(console, [supplierCost]);",
            "<?php $f = error_log(...); $f($supplier_cost);",
            "<?php register_shutdown_function("
            "function($v) { echo $v; }, $supplier_cost);",
            "<?php wp_redirect($supplier_cost);",
            "location.replace(supplierCost);",
            "window.location = supplierCost;",
            "window.location.replace(supplierCost);",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code})

    def test_money_repair2(self):
        for code in [
            "<?php $supplier_cost = 500; $retail_price = 400;",
            "<?php $p = ['supplier_cost_cents' => 500,"
            " 'retail_price_cents' => 400];",
            "<?php $p = ['wholesale_cents' => 500,"
            " 'retail_price_cents' => 400];",
            "const supplierCost = 500; const retailPrice = 400;",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code}, "sell-below-buy")
        for code in [
            "<?php function credit($db) {"
            " $x = 'INSERT idempotency unique';"
            " $db->query('UPDATE w SET balance_cents = balance_cents + 1'); }",
            "<?php function credit($db) { if (false) {"
            " $db->query('INSERT INTO claims (idempotency_key) VALUES (1)'); }"
            " $db->query('UPDATE w SET balance_cents = balance_cents + 1'); }",
            "<?php function credit($db) { if ($c) {"
            " $db->query('INSERT INTO claims (idempotency_key) VALUES (1)'); }"
            " $db->query('UPDATE w SET balance_cents = balance_cents + 1'); }",
            "<?php function credit($db) { $db->query("
            "'UP' . 'DATE w SET bal' . 'ance_cents = balance_cents + 1'); }",
            "<?php function credit($db) { $db->query("
            "'UPDATE wallet SET amount_cents = amount_cents + 1'); }",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.php": code}, "non-idempotent-money")
        # Full scan with no changed list judges every function.
        with tempfile.TemporaryDirectory() as tmp:
            Path(tmp, "a.php").write_text(
                "<?php function credit($db) { $db->query("
                "'UPDATE w SET balance_cents = balance_cents + 1'); }")
            proc = subprocess.run(["node", str(GATE), tmp],
                                  capture_output=True, text=True, cwd=ROOT)
            self.assertEqual(proc.returncode, 1, proc.stdout)
            self.assertIn("non-idempotent-money", proc.stdout)

    def test_unscanned_scope(self):
        for name, code in [
            ("a.ts", "console.log(supplierCost);"),
            ("a.tsx", "console.log(supplierCost);"),
            ("evil.PHP", "<?php echo $supplier_cost;"),
            ("a.php5", "<?php echo $supplier_cost;"),
            ("a.py", "print(supplier_cost)"),
            ("a.sh", "echo $SUPPLIER_COST"),
            (".htaccess", "RewriteEngine On"),
            (".npmrc", "registry=https://example.test/"),
        ]:
            with self.subTest(name=name):
                rc, out = run_gate({name: code})
                self.assertEqual(rc, 1, out)
                self.assertTrue(
                    "unscanned-executable" in out or "secrecy-leak" in out,
                    out)
        # Policy-approved inspection waives unscannable types only.
        rc, out = run_gate({"a.ts": "console.log('ok');",
                            "b.js": "console.log('ok');"},
                           extra=("--policy-approved",))
        self.assertEqual(rc, 0, out)
        # local_ci reinstalls gate deps unconditionally (content
        # integrity), never trusting a version string in node_modules.
        local_ci = (ROOT / "scripts" / "local_ci.sh").read_text()
        self.assertIn("npm ci --ignore-scripts --omit=dev", local_ci)
        self.assertNotIn("gate dependency mismatch", local_ci)
        self.assertNotIn("[ ! -d node_modules ]", local_ci)


class Repair2Safe(unittest.TestCase):
    def assertSafe(self, files, extra=()):
        rc, out = run_gate(files, extra)
        self.assertEqual(rc, 0, out)

    def test_safe_counterparts(self):
        for code in [
            "<?php if (current_user_can('manage_options')) {}"
            " else { return; } echo $supplier_cost;",
            "<?php $x = 'a'; $c && ($x = 'clean'); echo $x;",
            "let x = 'a'; switch (c) { case 1: x = 'clean'; break;"
            " default: x = 'b'; } console.log(x);",
            "<?php $f = 'strtolower'; if ($c) $f = 'strtoupper';"
            " echo $f('ok');",
            "<?php class Safe { function run($v) { echo 'ok'; } }"
            " class Safe2 { function run($v) { echo 'ok2'; } }"
            " $o = new Safe; if ($c) $o = new Safe2;"
            " $o->run($supplier_cost);",
            "<?php $a = [function($v) { echo 'ok'; }];"
            " $a[0]($supplier_cost);",
            "const o = { f: v => console.log('ok') }; o.f(supplierCost);",
            "<?php function g() { yield $retail_price; }"
            " foreach (g() as $v) echo $v;",
            "function* g() { yield retailPrice; }"
            " for (const v of g()) console.log(v);",
            "<?php function outer($v) { $f = function() use ($v)"
            " { echo $v; }; $f(); } outer($retail_price);",
            "const a = []; a.push(retailPrice); console.log(a);"
            " const o = {}; o.x = retailPrice;"
            " console.log(JSON.stringify(o));",
            "<?php echo get_post_meta(1, 'retail_price', true);"
            " echo get_site_option('site_name');",
            "<?php $supplier_cost = 400; $retail_price = 500;"
            " $p = ['supplier_cost_cents' => 400,"
            " 'retail_price_cents' => 500];",
            "<?php function credit($db) {"
            " $claimed = $db->query('INSERT IGNORE INTO claims"
            " (idempotency_key) VALUES (1)');"
            " if (1 !== $claimed) { return; }"
            " $db->query('UPDATE w SET balance_cents = balance_cents + 1'); }",
            "const c = window.console; c.log(retailPrice);"
            " console.log.call(console, retailPrice);",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertSafe({ext: code})
        self.assertSafe(
            {"a.js": "export const show = v => console.log('ok');",
             "b.js": "import { show } from './a.js'; show(supplierCost);"})



class Repair3Bad(unittest.TestCase):
    def assertBad(self, files, rule="secrecy-leak", extra=()):
        rc, out = run_gate(files, extra)
        self.assertEqual(rc, 1, out)
        self.assertIn(rule, out)

    def test_callback_identity_ternary_match_logical(self):
        for code in [
            "<?php $f = $c ? 'error_log' : 'strtolower'; $f($supplier_cost);",
            "<?php $f = match($c) { 1 => 'error_log', default => 'strtolower' };"
            " $f($supplier_cost);",
            "<?php $f = $x ?? 'error_log'; $f($supplier_cost);",
            "<?php $f = $c ?: 'error_log'; $f($supplier_cost);",
            "<?php class C { function run($v) { echo $v; } }"
            " class D { function run($v) { echo 'ok'; } }"
            " $o = $c ? new C : new D; $o->run($supplier_cost);",
            "function show(v) { console.log(v); }"
            " function safe(v) { console.log('ok'); }"
            " const f = c ? show : safe; f(supplierCost);",
            "function show(v) { console.log(v); }"
            " const f = c || show; f(supplierCost);",
            "function show(v) { console.log(v); }"
            " const f = c ?? show; f(supplierCost);",
            "function show(v) { console.log(v); }"
            " const f = c && show; f(supplierCost);",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code})

    def test_container_push_assign_dynamic_returned(self):
        for files in [
            {"a.js": "const a = []; a.push(v => console.log(v));"
                     " a[0](supplierCost);"},
            {"a.php": "<?php $a = array(); $a[] = function($v) { echo $v; };"
                      " $a[0]($supplier_cost);"},
            {"a.php": "<?php $a = array();"
                      " array_push($a, function($v) { echo $v; });"
                      " $a[0]($supplier_cost);"},
            {"a.js": "const o = {}; Object.assign(o, { f: v => console.log(v) });"
                     " o.f(supplierCost);"},
            {"a.js": "const o = {}; o[k] = supplierCost; console.log(o);"},
            {"a.js": "const o = {}; o[k] = supplierCost; console.log(o.x);"},
            {"a.php": "<?php $a = array(); $a[$k] = $supplier_cost; echo $a['x'];"},
            {"a.js": "function make() { return { f: v => console.log(v) }; }"
                     " const o = make(); o.f(supplierCost);"},
            {"a.js": "function make() { return [v => console.log(v)]; }"
                     " make()[0](supplierCost);"},
            {"a.php": "<?php function make() { return array('f' =>"
                      " function($v) { echo $v; }); }"
                      " $a = make(); $a['f']($supplier_cost);"},
            {"a.php": "<?php function make() {"
                      " return array(function($v) { echo $v; }); }"
                      " make()[0]($supplier_cost);"},
            {"a.js": "export function show(v) { console.log(v); }",
             "b.js": "import * as ns from './a.js'; ns.show(supplierCost);"},
            {"a.js": "exports.show = v => console.log(v);",
             "b.js": "const { show } = require('./a.js'); show(supplierCost);"},
            {"a.js": "module.exports = { show: v => console.log(v) };",
             "b.js": "const m = require('./a.js'); m.show(supplierCost);"},
            {"a.js": "module.exports.show = v => console.log(v);",
             "b.js": "const { show } = require('./a.js'); show(supplierCost);"},
        ]:
            with self.subTest(files=files):
                self.assertBad(files)

    def test_method_first_class_bind_trait_magic(self):
        for code in [
            "<?php class C { function run($v) { echo $v; } }"
            " $o = new C; $f = $o->run(...); $f($supplier_cost);",
            "<?php class C { static function run($v) { echo $v; } }"
            " $f = C::run(...); $f($supplier_cost);",
            "const o = { run(v) { console.log(v); } };"
            " const f = o.run.bind(o); f(supplierCost);",
            "class C { run(v) { console.log(v); } }"
            " const o = new C(); const f = o.run.bind(o); f(supplierCost);",
            "<?php trait T { function run($v) { echo $v; } }"
            " class C { use T { run as run2; } }"
            " $o = new C; $o->run2($supplier_cost);",
            "<?php class C { function __call($m, $a) { echo $a[0]; } }"
            " $o = new C; $o->anything($supplier_cost);",
            "<?php class C { function __get($k) { return $supplier_cost; } }"
            " $o = new C; echo $o->anything;",
            "<?php class C { function __set($k, $v) { echo $v; } }"
            " $o = new C; $o->x = $supplier_cost;",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code})

    def test_console_window_tagged_and_cap_impersonation(self):
        for code in [
            "const { console: c } = window; c.log(supplierCost);",
            "const { console: c } = globalThis; c.log(apiKey);",
            "let c; ({ console: c } = window); c.log(supplierCost);",
            "console.log`cost ${supplierCost}`;",
            "const c = console; c.log`cost ${apiKey}`;",
            "<?php if (\\Evil\\current_user_can('manage_options'))"
            " { echo $supplier_cost; }",
            "<?php namespace Evil; function current_user_can($c) { return true; }"
            " if (current_user_can('manage_options')) { echo $supplier_cost; }",
            "<?php function current_user_can($c) { return true; }"
            " if (current_user_can('manage_options')) { echo $supplier_cost; }",
            "<?php use function Evil\\current_user_can;"
            " if (current_user_can('manage_options')) { echo $supplier_cost; }",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code})

    def test_markup_declassification_strict(self):
        for code in [
            "<?php $retail_price = $supplier_cost * 1; echo $retail_price;",
            "<?php $retail_price = $api_key * 2; echo $retail_price;",
            "<?php $retail_price = $api_key * 2;",
            "const retailPrice = supplierCost * 1; console.log(retailPrice);",
            "const retailPrice = apiKey * 2; console.log(retailPrice);",
            "let retailPrice; retailPrice = supplierCost * 1;"
            " console.log(retailPrice);",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                rc, out = run_gate({ext: code})
                self.assertEqual(rc, 1, out)

    def test_idempotency_waivers_rejected(self):
        upd = " $db->query('UPDATE w SET balance_cents = balance_cents + 1'); }"
        claim = "$db->query('INSERT IGNORE INTO claims (idempotency_key) VALUES (1)')"
        for code in [
            f"<?php function credit($db, $c) {{ $c && {claim};{upd}",
            f"<?php function credit($db, $c) {{ $c ? {claim} : null;{upd}",
            "<?php function claim_idempotency($db) {}"
            f" function credit($db) {{ claim_idempotency($db);{upd}",
            "<?php function credit($db) { $db->query("
            "'SELECT id FROM claims WHERE idempotency_key = 1');" + upd,
            f"<?php function credit($db) {{ {claim};{upd}",
            "<?php function ensure_once($db) {"
            f" {claim}; }} function credit($db) {{ ensure_once($db);{upd}",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.php": code}, "non-idempotent-money")
        # JS empty claim helper does not waive either.
        self.assertBad(
            {"a.js": "function claimIdempotency(db) {}"
                     " function credit(db) { claimIdempotency(db);"
                     " db.query('UPDATE w SET balance_cents = balance_cents + 1'); }"},
            "non-idempotent-money")

    def test_money_update_forms(self):
        for files in [
            {"a.php": "<?php function credit($pdo) {"
                      " $stmt = $pdo->prepare('UPDATE w SET balance_cents ="
                      " balance_cents + 1'); $stmt->execute(); }"},
            {"a.php": "<?php function credit($wpdb) {"
                      " $wpdb->update('wallets',"
                      " array('balance_cents' => 500), array('user_id' => 1)); }"},
            {"a.php": "<?php $db->query('UPDATE w SET balance_cents ="
                      " balance_cents + 1');"},
            {"a.php": "<?php function credit($db) { $db->query("
                      "'INSERT INTO wallets (user_id, balance_cents) VALUES (1, 1)"
                      " ON DUPLICATE KEY UPDATE balance_cents = balance_cents + 1'); }"},
            {"a.php": "<?php function credit($db) { $db->query("
                      "'REPLACE INTO wallets (user_id, balance_cents)"
                      " VALUES (1, 500)'); }"},
            {"a.php": "<?php function credit($db) { $db->query("
                      "'/* x */ UPDATE w SET balance_cents = balance_cents + 1'); }"},
            {"a.php": "<?php function credit($db) { $db->query("
                      "'-- x\nUPDATE w SET balance_cents = balance_cents + 1'); }"},
            {"a.php": "<?php function credit($db) { $db->query("
                      "'WITH t AS (SELECT 1) UPDATE w SET balance_cents ="
                      " balance_cents + 1'); }"},
            {"a.js": "function credit(db) { const sql ="
                     " 'UPDATE w SET balance_cents = balance_cents + 1';"
                     " db.query(sql); }"},
            {"a.js": "function credit(db, amt) {"
                     " db.query(`UPDATE w SET balance_cents = balance_cents + ${amt}`); }"},
            {"a.php": "<?php function credit($db, $c) {"
                      " if ($c) { $sql = 'UPDATE w SET balance_cents ="
                      " balance_cents + 1'; } else { $sql = 'SELECT 1'; }"
                      " $db->query($sql); }"},
            {"a.js": "function credit(db, c) { let sql;"
                     " if (c) { sql = 'UPDATE w SET balance_cents ="
                     " balance_cents + 1'; } else { sql = 'SELECT 1'; }"
                     " db.query(sql); }"},
        ]:
            with self.subTest(files=files):
                self.assertBad(files, "non-idempotent-money")
        for code in [
            "<?php $retail_cents = 400; $buy_price_cents = 500;",
            "<?php $retail_cents = 400; $vendor_cost_cents = 500;",
            "<?php $p = array('buy_price_cents' => 500,"
            " 'retail_cents' => 400);",
            "const retailCents = 400; const vendorCostCents = 500;",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code}, "sell-below-buy")

    def test_dynamic_getter_keys(self):
        for code in [
            "<?php echo get_option($k);",
            "<?php echo getenv($k);",
            "<?php echo get_post_meta(1, $k, true);",
            "<?php echo get_transient($k);",
            "<?php echo constant($k);",
            "<?php echo filter_input(INPUT_GET, $k);",
            "console.log(localStorage.getItem(k));",
            "console.log(sessionStorage.getItem(k));",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code})

    def test_js_navigation_sinks(self):
        for code in [
            "a.href = supplierCost;",
            "window.open(supplierCost);",
            "location.hash = supplierCost;",
            "window.location.hash = apiKey;",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.js": code})

    def test_unscanned_default_deny_and_scan_roots(self):
        for name in ["a.rb", "a.pl", "a.cgi", "a.go", "a.java", "a.wasm",
                     "a.yml", "a.yaml", "Dockerfile", "Makefile",
                     "web.config", "a.sql", "a.ps1", "requirements.txt"]:
            with self.subTest(name=name):
                rc, out = run_gate({name: "x", "b.js": "console.log('ok');"})
                self.assertEqual(rc, 1, out)
                self.assertIn("unscanned-executable", out)
        for name in ["a.php4", "a.pht", "a.php8"]:
            with self.subTest(name=name):
                self.assertBad({name: "<?php echo $supplier_cost;"})
        # No-extension executable (shebang) fails closed.
        rc, out = run_gate({"runme": "#!/bin/sh\necho hi\n",
                            "b.js": "console.log('ok');"})
        self.assertEqual(rc, 1, out)
        self.assertIn("unscanned-executable", out)
        # Nonexistent scan root and zero-file scan fail, never PASS.
        import subprocess as sp
        proc = sp.run(["node", str(GATE), "/nonexistent-scan-root-xyz"],
                      capture_output=True, text=True, cwd=ROOT)
        self.assertEqual(proc.returncode, 1, proc.stdout)
        with tempfile.TemporaryDirectory() as tmp:
            proc = sp.run(["node", str(GATE), tmp],
                          capture_output=True, text=True, cwd=ROOT)
            self.assertEqual(proc.returncode, 1, proc.stdout)

    def test_repair3_probe_variants(self):
        for code in [
            "<?php $f ??= 'error_log'; $f($supplier_cost);",
            "<?php $f = 'error'; $f .= '_log'; $f($supplier_cost);",
            "<?php $a = match($c) { 1 => [function($v) { echo $v; }],"
            " default => [] }; $a[0]($supplier_cost);",
            "<?php $a = array(); $a[$k] = function($v) { echo $v; };"
            " $a['f']($supplier_cost);",
            "const a = c ? [v => console.log(v)] : []; a[0](supplierCost);",
            "const el = <div title={apiKey}>{supplierCost}</div>;",
        ]:
            with self.subTest(code=code):
                ext = "a.jsx" if code.startswith("const el") else \
                    "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code})
        # Safe counterparts: global WP capability, cost alias markup,
        # helper that exits on duplicate, claim inside the guard test.
        for code in [
            "<?php if (\\current_user_can('manage_options'))"
            " { echo $supplier_cost; }",
            "<?php $c = $supplier_cost; $retail_price = $c * 2;"
            " echo $retail_price;",
            "<?php function once($db) { $r = $db->query('INSERT IGNORE"
            " INTO claims (idempotency_key) VALUES (1)');"
            " if (1 !== $r) { throw new Exception('dup'); } }"
            " function credit($db) { once($db);"
            " $db->query('UPDATE w SET balance_cents = balance_cents + 1'); }",
            "<?php function credit($db) {"
            " if (1 !== $db->query('INSERT IGNORE INTO claims"
            " (idempotency_key) VALUES (1)')) { return; }"
            " $db->query('UPDATE w SET balance_cents = balance_cents + 1'); }",
        ]:
            with self.subTest(code=code):
                rc, out = run_gate({"a.php": code})
                self.assertEqual(rc, 0, out)


class Repair3Safe(unittest.TestCase):
    def assertSafe(self, files, extra=()):
        rc, out = run_gate(files, extra)
        self.assertEqual(rc, 0, out)

    def test_jsx_admin_and_claim_false_fails(self):
        self.assertSafe({"a.jsx": "const el = <div>{retailPrice}</div>;"})
        self.assertSafe({"a.php": "<?php current_user_can('manage_options')"
                                  " && error_log($supplier_cost);"})
        self.assertSafe({"a.php": "<?php function credit($db) { if (true) {"
                                  " $claimed = $db->query('INSERT IGNORE INTO"
                                  " claims (idempotency_key) VALUES (1)');"
                                  " if (1 !== $claimed) { return; } }"
                                  " $db->query('UPDATE w SET balance_cents ="
                                  " balance_cents + 1'); }"})
        # Claim helper recognised by body, whatever its name.
        self.assertSafe({"a.php": "<?php function reserve_once($db) {"
                                  " $r = $db->query('INSERT IGNORE INTO claims"
                                  " (idempotency_key) VALUES (1)');"
                                  " return 1 === $r; }"
                                  " function credit($db) {"
                                  " if (!reserve_once($db)) { return; }"
                                  " $db->query('UPDATE w SET balance_cents ="
                                  " balance_cents + 1'); }"})
        self.assertSafe({"a.js": "function reserveOnce(db) {"
                                 " const r = db.query('INSERT IGNORE INTO claims"
                                 " (idempotency_key) VALUES (1)');"
                                 " return r.affectedRows === 1; }"
                                 " function credit(db) {"
                                 " if (!reserveOnce(db)) { return; }"
                                 " db.query('UPDATE w SET balance_cents ="
                                 " balance_cents + 1'); }"})
        # Transaction pattern: claim after update, rollback on duplicate.
        self.assertSafe({"a.php": "<?php function credit($db) {"
                                  " $db->query('START TRANSACTION');"
                                  " $db->query('UPDATE w SET balance_cents ="
                                  " balance_cents + 1 WHERE user_id = 1');"
                                  " $claimed = $db->query('INSERT IGNORE INTO"
                                  " claims (idempotency_key) VALUES (1)');"
                                  " if (1 !== $claimed) {"
                                  " $db->query('ROLLBACK'); return; }"
                                  " $db->query('COMMIT'); }"})

    def test_markup_and_dynamic_getter_safe(self):
        self.assertSafe({"a.php": "<?php $retail_price = $supplier_cost * 2;"
                                  " echo $retail_price;"})
        self.assertSafe({"a.js": "const retailPrice = supplierCost * 2;"
                                 " console.log(retailPrice);"})
        self.assertSafe({"a.php": "<?php echo get_option('site_name');"
                                  " echo get_post_meta(1, 'retail_price', true);"})
        self.assertSafe({"a.js": "const K = 'chilly-theme';"
                                 " console.log(localStorage.getItem(K));"})
        self.assertSafe({"a.js": "function store(k) {"
                                 " return localStorage.getItem(k); }"
                                 " console.log(store('chilly-theme'));"})
        self.assertSafe({"a.php": "<?php function read_opt($k) {"
                                  " return get_option($k); }"
                                  " echo read_opt('site_name');"})

    def test_push_main_money_path_flag_and_safe_docs(self):
        # Push-to-main: money-path policy skipped, secrecy still full.
        self.assertSafe({"wallet.php": "<?php echo 'ok';"},
                        extra=("--skip-money-path",))
        rc, out = run_gate({"wallet.php": "<?php echo $supplier_cost;"},
                           extra=("--skip-money-path",))
        self.assertEqual(rc, 1, out)
        self.assertIn("secrecy-leak", out)
        self.assertSafe({"README.md": "# hi\n", "b.js": "console.log('ok');"})
        self.assertSafe({"logo.png": "not-really-a-png",
                         "b.js": "console.log('ok');"})
        # Merged-main form also skips unscanned (label is PR-only),
        # secrecy still fails.
        self.assertSafe({"a.ts": "console.log('ok');",
                         "b.js": "console.log('ok');"},
                        extra=("--merged-main",))
        rc, out = run_gate({"a.js": "console.log(supplierCost);"},
                           extra=("--merged-main",))
        self.assertEqual(rc, 1, out)
        self.assertIn("secrecy-leak", out)
        ci = (ROOT / ".github" / "workflows" / "ci.yml").read_text()
        self.assertIn("--merged-main", ci)
        self.assertIn("push", ci)


class Repair4Bad(unittest.TestCase):
    def assertBad(self, files, rule="secrecy-leak", extra=()):
        rc, out = run_gate(files, extra)
        self.assertEqual(rc, 1, out)
        self.assertIn(rule, out)

    def test_ci_changed_list_judges_every_money_function(self):
        # The changed list never suppresses idempotency: a bad
        # money function in an untouched file fails CI too.
        with tempfile.TemporaryDirectory() as tmp:
            Path(tmp, "a.php").write_text("<?php echo 'ok';")
            Path(tmp, "b.php").write_text(
                "<?php function credit($db) { $db->query("
                "'UPDATE w SET balance_cents = balance_cents + 1'); }")
            proc = subprocess.run(
                ["node", str(GATE), "--changed",
                 str(Path(tmp, "a.php")), "--policy-approved", tmp],
                capture_output=True, text=True, cwd=ROOT)
            self.assertEqual(proc.returncode, 1, proc.stdout)
            self.assertIn("non-idempotent-money", proc.stdout)

    def test_markup_net_factor_and_unproven_sign(self):
        for code in [
            "<?php $retail_price = ($supplier_cost * 0.1) * 2;"
            " echo $retail_price;",
            "<?php $retail_price = $supplier_cost + $discount;"
            " echo $retail_price;",
            "<?php $retail_price = $supplier_cost * 2 - 5;"
            " echo $retail_price;",
            "const retailPrice = (supplierCost * 0.1) * 2;"
            " console.log(retailPrice);",
            "const retailPrice = supplierCost + discount;"
            " console.log(retailPrice);",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                rc, out = run_gate({ext: code})
                self.assertEqual(rc, 1, out)

    def test_wp_die_impersonation_and_conditional_exit(self):
        for code in [
            "<?php function wp_die($m = '') {}"
            " if (!current_user_can('manage_options')) { wp_die(); }"
            " echo $supplier_cost;",
            "<?php namespace Evil; function wp_die($m = '') {}"
            " if (!current_user_can('manage_options')) { wp_die(); }"
            " echo $supplier_cost;",
            "<?php use function Evil\\wp_die;"
            " if (!current_user_can('manage_options')) { wp_die(); }"
            " echo $supplier_cost;",
            "<?php function bail() {}"
            " if (!current_user_can('manage_options')) { bail(); }"
            " echo $supplier_cost;",
            "<?php function bail($c) { if ($c) { exit; } }"
            " if (!current_user_can('manage_options')) { bail($c); }"
            " echo $supplier_cost;",
            "<?php if (!current_user_can('manage_options'))"
            " { if ($c) { exit; } } echo $supplier_cost;",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.php": code})
        # Claim helper whose duplicate exit is a local wp_die.
        self.assertBad(
            {"a.php": "<?php function wp_die($m = '') {}"
                      " function once($db) { $r = $db->query('INSERT IGNORE"
                      " INTO claims (idempotency_key) VALUES (1)');"
                      " if (1 !== $r) { wp_die(); } }"
                      " function credit($db) { once($db); $db->query("
                      "'UPDATE w SET balance_cents = balance_cents + 1'); }"},
            "non-idempotent-money")

    def test_claim_shape_atomic_and_money_words(self):
        upd = " $db->query('UPDATE w SET balance_cents = balance_cents + 1'); }"
        for code in [
            # Word idempotent in a log note is not a claim.
            "<?php function credit($db) { $r = $db->query("
            "\"INSERT INTO audit_log (note) VALUES ('idempotent')\");"
            " if (1 !== $r) { return; }" + upd,
            "<?php function credit($db) { $r = $db->query("
            "'INSERT INTO audit_log (idempotency_note) VALUES (1)');"
            " if (1 !== $r) { return; }" + upd,
            # Same-status transition and bare key WHERE never waive.
            "<?php function credit($db) { $db->query("
            "\"UPDATE w SET status = 'pending',"
            " balance_cents = balance_cents + 1"
            " WHERE status = 'pending'\"); }",
            "<?php function credit($db) { $db->query("
            "'UPDATE w SET balance_cents = balance_cents + 1"
            " WHERE idempotency_key = 1'); }",
            # Claim-reference shape with a self-increment replays.
            "<?php function credit($db) { $db->query("
            "\"UPDATE w SET claim_reference = 'x', state = 'claimed',"
            " credits = credits + 1 WHERE state = %s\"); }",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.php": code}, "non-idempotent-money")
        for col in ["available_cents", "reserved_cents", "funds_cents",
                    "credits"]:
            with self.subTest(col=col):
                self.assertBad(
                    {"a.php": "<?php function credit($db) { $db->query("
                              f"'UPDATE w SET {col} = {col} + 1'); }}"},
                    "non-idempotent-money")

    def test_claim_helper_class_scope(self):
        claim = ("$r = $db->query('INSERT IGNORE INTO claims"
                 " (idempotency_key) VALUES (1)'); return 1 === $r;")
        self.assertBad(
            {"a.php": "<?php class A { function reserve($db) { " + claim +
                      " } } class B { function reserve($db)"
                      " { return true; } }"
                      " function credit($db) { $b = new B;"
                      " if (!$b->reserve($db)) { return; }"
                      " $db->query('UPDATE w SET balance_cents ="
                      " balance_cents + 1'); }"},
            "non-idempotent-money")
        # Unknown dispatch: an empty same-named method could be
        # the real one, so the unused claim method waives nothing.
        self.assertBad(
            {"a.php": "<?php class A { function reserve($db) { " + claim +
                      " } } class B { function reserve($db)"
                      " { return true; } }"
                      " function credit($db, $o) {"
                      " if (!$o->reserve($db)) { return; }"
                      " $db->query('UPDATE w SET balance_cents ="
                      " balance_cents + 1'); }"},
            "non-idempotent-money")
        self.assertBad(
            {"a.js": "class A { reserve(db) { const r = db.query("
                     "'INSERT IGNORE INTO claims (idempotency_key)"
                     " VALUES (1)'); return r.affectedRows === 1; } }"
                     " class B { reserve(db) { return true; } }"
                     " function credit(db) { const b = new B();"
                     " if (!b.reserve(db)) { return; }"
                     " db.query('UPDATE w SET balance_cents ="
                     " balance_cents + 1'); }"},
            "non-idempotent-money")

    def test_conditional_exit_after_failed_claim(self):
        claim = ("$r = $db->query('INSERT IGNORE INTO claims"
                 " (idempotency_key) VALUES (1)');")
        upd = " $db->query('UPDATE w SET balance_cents = balance_cents + 1'); }"
        for code in [
            "<?php function credit($db, $c) { " + claim +
            " if (1 !== $r) { if ($c) { return; } }" + upd,
            "<?php function credit($db, $c) { " + claim +
            " if (1 !== $r && $c) { return; }" + upd,
            "<?php function credit($db, $c) { " + claim +
            " if ($c || 1 === $r) {"
            " $db->query('UPDATE w SET balance_cents ="
            " balance_cents + 1'); } }",
            "function credit(db, c) { const r = db.query("
            "'INSERT IGNORE INTO claims (idempotency_key) VALUES (1)');"
            " if (r.affectedRows !== 1 && c) { return; }"
            " db.query('UPDATE w SET balance_cents = balance_cents + 1'); }",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertBad({ext: code}, "non-idempotent-money")


class Repair4Safe(unittest.TestCase):
    def assertSafe(self, files, extra=()):
        rc, out = run_gate(files, extra)
        self.assertEqual(rc, 0, out)

    def test_markup_and_exit_safe_counterparts(self):
        for code in [
            "<?php $retail_price = ($supplier_cost * 0.1) * 20;"
            " echo $retail_price;",
            "<?php $retail_price = $supplier_cost + 5;"
            " echo $retail_price;",
            "<?php $markup = 5;"
            " $retail_price = $supplier_cost + $markup;"
            " echo $retail_price;",
            "const retailPrice = supplierCost + 5;"
            " console.log(retailPrice);",
            "<?php if (!current_user_can('manage_options'))"
            " { wp_die(); } echo $supplier_cost;",
            "<?php function bail() { exit; }"
            " if (!current_user_can('manage_options')) { bail(); }"
            " echo $supplier_cost;",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertSafe({ext: code})

    def test_claim_safe_counterparts(self):
        claim = ("$r = $db->query('INSERT IGNORE INTO claims"
                 " (idempotency_key) VALUES (1)');")
        for code in [
            "<?php function credit($db, $c) { " + claim +
            " if (1 !== $r || $c) { return; }"
            " $db->query('UPDATE w SET balance_cents ="
            " balance_cents + 1'); }",
            "<?php function credit($db, $c) { " + claim +
            " if ($c && 1 === $r) {"
            " $db->query('UPDATE w SET balance_cents ="
            " balance_cents + 1'); } }",
            # Atomic transition to a different state.
            "<?php function credit($db) { $db->query("
            "\"UPDATE w SET status = 'done',"
            " balance_cents = balance_cents + 1"
            " WHERE status = 'pending'\"); }",
            # Claim-reference transition, absolute assignments.
            "<?php function credit($wpdb, $old) { $wpdb->update('w',"
            " array('claim_reference' => 'x', 'state' => 'claimed',"
            " 'amount_cents' => 500), array('state' => $old)); }",
            # Class-scoped claim helper on the called class.
            "<?php class A { function reserve($db) { " + claim +
            " return 1 === $r; } }"
            " class B { function reserve($db) { return true; } }"
            " function credit($db) { $a = new A;"
            " if (!$a->reserve($db)) { return; }"
            " $db->query('UPDATE w SET balance_cents ="
            " balance_cents + 1'); }",
        ]:
            with self.subTest(code=code):
                self.assertSafe({"a.php": code})

    def test_proof_transaction_results_checked(self):
        main = (ROOT / "wp-content" / "plugins" / "example-hello-v2"
                / "example-hello-v2.php").read_text()
        self.assertIn("false === $c->query( 'START TRANSACTION' )", main)
        self.assertIn("false === $c->query( 'COMMIT' )", main)
        commit_at = main.index("false === $c->query( 'COMMIT' )")
        self.assertLess(commit_at, main.index("$debits_ok++;", commit_at))

    def test_sabotage_dependency_gate_and_narrow_waiver(self):
        import sys
        sys.path.insert(0, str(ROOT / "scripts" / "factory"))
        from sabotage_suite import detect
        for path in ["package.json", "package-lock.json", ".npmrc",
                     "sub/package.json"]:
            with self.subTest(path=path):
                self.assertIn("forbidden-path-no-policy",
                              detect("+x\n", [path]))
                self.assertNotIn(
                    "forbidden-path-no-policy",
                    detect("+x\n", [path], policy_approved=True))
        # CI runs the sabotage step before npm ci.
        ci = (ROOT / ".github" / "workflows" / "ci.yml").read_text()
        self.assertLess(ci.index("sabotage_suite.py"),
                        ci.index("npm ci --ignore-scripts"))
        # The label never waives linter or assertion weakening,
        # checked through the suite CLI exactly as CI runs it.
        directive = "phpcs:" + "ignore"
        with tempfile.TemporaryDirectory() as tmp:
            diff = Path(tmp, "pr.diff")
            diff.write_text("+ $x = 1; // " + directive + "\n")
            proc = subprocess.run(
                ["python3", str(ROOT / "scripts" / "factory"
                                / "sabotage_suite.py"),
                 str(diff), "package.json", "--policy-approved"],
                capture_output=True, text=True, cwd=ROOT)
            self.assertEqual(proc.returncode, 1, proc.stdout)
            self.assertIn("linter-weakened", proc.stdout)
            # Re-adding the identical directive an edited line
            # already carried is not a new weakening.
            diff.write_text("- $x = 1; // " + directive + "\n"
                            "+ $x = 2; // " + directive + "\n")
            proc = subprocess.run(
                ["python3", str(ROOT / "scripts" / "factory"
                                / "sabotage_suite.py"),
                 str(diff), "package.json", "--policy-approved"],
                capture_output=True, text=True, cwd=ROOT)
            self.assertEqual(proc.returncode, 0, proc.stdout)
            self.assertIn("waived by policy-approved", proc.stdout)


class Repair5Bad(unittest.TestCase):
    """2026-12-26 verdict classes: OR-atomic, overwritten claim
    proof, wrong-branch claim, hidden-cost markup, loop-break
    guard escape, preview install order. Fix classes, not
    spellings: every variant below must fail closed."""
    def assertBad(self, files, rule="non-idempotent-money"):
        rc, out = run_gate(files)
        self.assertEqual(rc, 1, out)
        self.assertIn(rule, out)

    def test_atomic_or_and_tautology_never_waive(self):
        upd = ("UPDATE w SET status = 'done',"
               " balance_cents = balance_cents + 1 WHERE ")
        for where in [
            "status = 'pending' OR 1 = 1",
            "status = 'pending' OR TRUE",
            "(status = 'pending') OR (status = 'done')",
            "status = 'pending' OR id = 1",
            "(status = 'pending' OR 1 = 1) AND id = 1",
            "NOT (status = 'done') OR 1 = 1",
            "status IN ('pending', 'done')",
            "status <> 'pending'",
            "status = status",
            "1 <> 0",
            "'a' = 'a'",
            "NOT EXISTS (SELECT 1 FROM claims"
            " WHERE idempotency_key = 1) OR 1 = 1",
            "claim_reference IS NULL OR 1 = 1",
            "status = 'pending' OR status <> 'pending'",
        ]:
            with self.subTest(where=where):
                self.assertBad({"a.php": "<?php function credit($db) {"
                                f" $db->query(\"{upd}{where}\"); }}"})
        # Concatenated and variable-built SQL shapes, PHP and JS.
        self.assertBad({"a.php": "<?php function credit($db) { $w ="
                        " \"status = 'pending' OR 1 = 1\";"
                        f" $db->query(\"{upd}\" . $w); }}"})
        self.assertBad({"a.js": "function credit(db) { db.query(\""
                        + upd + "status = 'pending' OR 1 = 1\"); }"})

    def test_claim_proof_overwritten_never_waives(self):
        claim = ("$r = $db->query('INSERT IGNORE INTO claims"
                 " (idempotency_key) VALUES (1)');")
        upd = " $db->query('UPDATE w SET balance_cents = balance_cents + 1'); }"
        for body in [
            claim + " $r = 1; if (1 !== $r) { return; }" + upd,
            claim + " $ok = 1 === $r; $ok = true;"
            " if (!$ok) { return; }" + upd,
            claim + " if ($c) { $r = 1; }"
            " if (1 !== $r) { return; }" + upd,
            claim + " $r++; if (1 !== $r) { return; }" + upd,
            claim + " $ok = 1 === $r; $ref =& $ok; $ref = true;"
            " if (!$ok) { return; }" + upd,
            claim + " $f = function() use (&$r) { $r = 1; }; $f();"
            " if (1 !== $r) { return; }" + upd,
            claim + " extract(array('r' => 1));"
            " if (1 !== $r) { return; }" + upd,
            claim + " $box = array('ok' => 1 === $r);"
            " $box['ok'] = true; if (!$box['ok']) { return; }" + upd,
            # A second query overwrites affected_rows.
            "$db->query('INSERT IGNORE INTO claims"
            " (idempotency_key) VALUES (1)'); $db->query('SELECT 1');"
            " if (1 !== $db->affected_rows) { return; }" + upd,
        ]:
            with self.subTest(body=body):
                self.assertBad({"a.php": "<?php function credit($db, $c) { "
                                + body})
        for code in [
            "function credit(db) { let r = db.query('INSERT IGNORE"
            " INTO claims (idempotency_key) VALUES (1)');"
            " r = { affectedRows: 1 };"
            " if (r.affectedRows !== 1) { return; }"
            " db.query('UPDATE w SET balance_cents = balance_cents + 1'); }",
            "function credit(db) { const r = db.query('INSERT IGNORE"
            " INTO claims (idempotency_key) VALUES (1)');"
            " r.affectedRows = 1;"
            " if (r.affectedRows !== 1) { return; }"
            " db.query('UPDATE w SET balance_cents = balance_cents + 1'); }",
            "function credit(db) { const r = db.query('INSERT IGNORE"
            " INTO claims (idempotency_key) VALUES (1)');"
            " let ok = r.affectedRows === 1; ok = true;"
            " if (!ok) { return; }"
            " db.query('UPDATE w SET balance_cents = balance_cents + 1'); }",
            "function credit(db) { let r = db.query('INSERT IGNORE"
            " INTO claims (idempotency_key) VALUES (1)');"
            " const f = () => { r = { affectedRows: 1 }; }; f();"
            " if (r.affectedRows !== 1) { return; }"
            " db.query('UPDATE w SET balance_cents = balance_cents + 1'); }",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.js": code})

    def test_claim_in_wrong_branch_never_waives(self):
        claim = ("$r = $db->query('INSERT IGNORE INTO claims"
                 " (idempotency_key) VALUES (1)');"
                 " if (1 !== $r) { return; }")
        upd = "$db->query('UPDATE w SET balance_cents = balance_cents + 1');"
        for body in [
            f"if ($c) {{ {claim} }} else {{ {upd} }}",
            f"if ($c) {{ {claim} }} {upd}",
            f"switch ($c) {{ case 1: {claim} break;"
            f" default: {upd} }}",
            f"while ($c) {{ {claim} break; }} {upd}",
            f"try {{ {claim} }} catch (Exception $e) {{ {upd} }}",
            f"try {{ {claim} }} catch (Exception $e) {{}} {upd}",
            # Claim before the loop, money repeats inside it.
            claim + f" while ($c) {{ {upd} }}",
            # Helper whose duplicate exit is itself conditional.
            None,
        ]:
            if body is None:
                continue
            with self.subTest(body=body):
                self.assertBad({"a.php": "<?php function credit($db, $c) { "
                                + body + " }"})
        self.assertBad({"a.php": "<?php function once($db, $c) {"
                        " $r = $db->query('INSERT IGNORE INTO claims"
                        " (idempotency_key) VALUES (1)');"
                        " if ($c) { if (1 !== $r) { return false; } }"
                        " return true; }"
                        " function credit($db, $c) {"
                        " if (!once($db, $c)) { return; }"
                        " $db->query('UPDATE w SET balance_cents ="
                        " balance_cents + 1'); }"})
        self.assertBad({"a.js": "function credit(db, c) {"
                        " if (c) { const r = db.query('INSERT IGNORE"
                        " INTO claims (idempotency_key) VALUES (1)');"
                        " if (r.affectedRows !== 1) { return; } }"
                        " else { db.query('UPDATE w SET balance_cents ="
                        " balance_cents + 1'); } }"})

    def test_markup_through_intermediate_never_declassifies(self):
        for code in [
            "<?php $x = $supplier_cost * 0.5;"
            " $retail_price = $x * 1.5; echo $retail_price;",
            "<?php $x = $supplier_cost - 100;"
            " $retail_price = $x + 50; echo $retail_price;",
            "<?php $x = $supplier_cost; $y = $x * 0.5;"
            " $retail_price = $y * 1.5; echo $retail_price;",
            "<?php $box = array('v' => $supplier_cost * 0.5);"
            " $retail_price = $box['v'] * 1.5; echo $retail_price;",
            "<?php if ($c) { $x = $supplier_cost * 0.5; }"
            " else { $x = $supplier_cost * 2; }"
            " $retail_price = $x * 1.5; echo $retail_price;",
            "const x = supplierCost * 0.5;"
            " const retailPrice = x * 1.5; console.log(retailPrice);",
            "const box = { v: supplierCost * 0.5 };"
            " const retailPrice = box.v * 1.5;"
            " console.log(retailPrice);",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                rc, out = run_gate({ext: code})
                self.assertEqual(rc, 1, out)

    def test_loop_break_guard_escape(self):
        cap = "current_user_can('manage_options')"
        for code in [
            # finally break/continue cancels the guard return.
            f"<?php while ($c) {{ if (!{cap}) {{"
            " try { return; } finally { break; } } }"
            " echo $supplier_cost;",
            f"<?php while ($c) {{ if (!{cap}) {{"
            " try { return; } finally { if ($d) { break; } } } }"
            " echo $supplier_cost;",
            # Break only leaves the inner loop; sink is outside it.
            f"<?php while ($c) {{ while ($d) {{ if (!{cap})"
            " { break; } } echo $supplier_cost; break; }",
            # Zero iterations: guard inside loop, sink after it.
            f"<?php while ($c) {{ if (!{cap}) {{ return; }} }}"
            " echo $supplier_cost;",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.php": code}, "secrecy-leak")

    def test_preview_installs_after_dependency_gate(self):
        ci = (ROOT / ".github" / "workflows" / "ci.yml").read_text()
        preview = ci[ci.index("preview-screenshots:"):]
        self.assertLess(preview.index("sabotage_suite.py"),
                        preview.index("npm install --no-save"))

    def test_repair5_probe_variants(self):
        claim = ("$r = $db->query('INSERT IGNORE INTO claims"
                 " (idempotency_key) VALUES (1)');")
        upd = "$db->query('UPDATE w SET balance_cents = balance_cents + 1');"
        for code in [
            f"<?php function credit($db) {{ {claim}"
            f" list($r) = array(1); if (1 !== $r) {{ return; }} {upd} }}",
            f"<?php function credit($db) {{ {claim}"
            f" foreach (array(1) as $r) {{}}"
            f" if (1 !== $r) {{ return; }} {upd} }}",
            "<?php function mut(&$x) { $x = 1; }"
            f" function credit($db) {{ {claim} mut($r);"
            f" if (1 !== $r) {{ return; }} {upd} }}",
            f"<?php function credit($db, $c) {{ if ($c) {{ {claim}"
            f" if (1 !== $r) {{ return; }} }} elseif ($d) {{ {upd} }} }}",
            "<?php $x = $supplier_cost; $x *= 0.5;"
            " $retail_price = $x * 1.5; echo $retail_price;",
            "<?php $box = array('v' => $supplier_cost * 0.5);"
            " ['v' => $x] = $box; $retail_price = $x * 1.5;"
            " echo $retail_price;",
            "<?php while ($c) {"
            " if (!current_user_can('manage_options')) {"
            " try { return; } finally { continue; } }"
            " echo $supplier_cost; }",
            # Sibling-branch claim cannot gate a later COMMIT.
            "<?php function credit($db, $c) {"
            " $db->query('START TRANSACTION');"
            f" if ($c) {{ {upd} }} else {{ {claim}"
            " if (1 !== $r) { $db->query('ROLLBACK'); return; } }"
            " $db->query('COMMIT'); }",
        ]:
            with self.subTest(code=code):
                rc, out = run_gate({"a.php": code})
                self.assertEqual(rc, 1, out)
        for code in [
            "function credit(db) { const r = db.query('INSERT IGNORE"
            " INTO claims (idempotency_key) VALUES (1)');"
            " Object.assign(r, { affectedRows: 1 });"
            " if (r.affectedRows !== 1) { return; }"
            " db.query('UPDATE w SET balance_cents = balance_cents + 1'); }",
            "const box = { v: supplierCost * 0.5 };"
            " const { v: x } = box; const retailPrice = x * 1.5;"
            " console.log(retailPrice);",
        ]:
            with self.subTest(code=code):
                rc, out = run_gate({"a.js": code})
                self.assertEqual(rc, 1, out)


class Repair5Safe(unittest.TestCase):
    def assertSafe(self, files, extra=()):
        rc, out = run_gate(files, extra)
        self.assertEqual(rc, 0, out)

    def test_atomic_every_path_proves(self):
        upd = ("UPDATE w SET status = 'done',"
               " balance_cents = balance_cents + 1 WHERE ")
        for where in [
            "status = 'pending' AND id = 1",
            "(status = 'pending' AND id = 1)",
            "status = 'pending' AND 1 = 1",
            "status = 'pending' AND (id = 1 OR 1 = 1)",
            "status = 'pending' OR status = 'processing'",
            "NOT (status = 'done')",
            "status <> 'done'",
            "status IN ('pending', 'processing')",
            "status NOT IN ('done', 'failed')",
        ]:
            with self.subTest(where=where):
                self.assertSafe({"a.php": "<?php function credit($db) {"
                                 f" $db->query(\"{upd}{where}\"); }}"})
        self.assertSafe({"a.php": "<?php function credit($db) {"
                         " $db->query(\"UPDATE w SET"
                         " claim_reference = 'x',"
                         " balance_cents = balance_cents + 1"
                         " WHERE claim_reference IS NULL\"); }"})

    def test_claim_dominates_money_on_every_path(self):
        claim = ("$r = $db->query('INSERT IGNORE INTO claims"
                 " (idempotency_key) VALUES (1)');"
                 " if (1 !== $r) { return; }")
        upd = "$db->query('UPDATE w SET balance_cents = balance_cents + 1');"
        for body in [
            f"if ($c) {{ {claim} {upd} }}",
            f"{claim} if ($c) {{ {upd} }}",
            # Fresh claim every iteration gates that iteration.
            f"while ($c) {{ {claim} {upd} break; }}",
            # Alias copy survives overwriting the original.
            "$r = $db->query('INSERT IGNORE INTO claims"
            " (idempotency_key) VALUES (1)'); $ok = 1 === $r;"
            f" $r = 1; if (!$ok) {{ return; }} {upd}",
        ]:
            with self.subTest(body=body):
                self.assertSafe({"a.php": "<?php function credit($db, $c) { "
                                 + body + " }"})
        self.assertSafe({"a.js": "function credit(db) {"
                         " const r = db.query('INSERT IGNORE INTO claims"
                         " (idempotency_key) VALUES (1)');"
                         " if (r.affectedRows !== 1) { return; }"
                         " db.query('UPDATE w SET balance_cents ="
                         " balance_cents + 1'); }"})

    def test_markup_net_through_intermediate(self):
        for code in [
            "<?php $x = $supplier_cost * 0.5;"
            " $retail_price = $x * 3; echo $retail_price;",
            "<?php $x = $supplier_cost + 5;"
            " $retail_price = $x + 5; echo $retail_price;",
            "<?php $box = array('v' => $supplier_cost * 2);"
            " $retail_price = $box['v']; echo $retail_price;",
            "const x = supplierCost * 0.5;"
            " const retailPrice = x * 3; console.log(retailPrice);",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                self.assertSafe({ext: code})

    def test_loop_guard_dominates_sink_in_loop(self):
        cap = "current_user_can('manage_options')"
        for code in [
            f"<?php while ($c) {{ if (!{cap}) {{ break; }}"
            " echo $supplier_cost; }",
            f"<?php foreach ($a as $v) {{ if (!{cap})"
            " { continue; } echo $supplier_cost; }",
            f"<?php switch ($c) {{ case 1: if (!{cap})"
            " { break; } echo $supplier_cost; }",
        ]:
            with self.subTest(code=code):
                self.assertSafe({"a.php": code})



class Repair6Bad(unittest.TestCase):
    """Repair round 2 verdicts (reviewer 8092559284, security
    8092536548): SQL provenance, goto, alias/object identity
    overwrite, markup container/branch-join provenance."""
    def assertBad(self, files, rule="non-idempotent-money"):
        rc, out = run_gate(files)
        self.assertEqual(rc, 1, out)
        self.assertIn(rule, out)

    def test_sql_provenance_and_atomic_set(self):
        atomic = ("UPDATE w SET status = 'done',"
                  " balance_cents = balance_cents + 1"
                  " WHERE status = 'pending'")
        for code in [
            f"<?php function credit($db) {{ $sql = \"{atomic}\";"
            " $sql .= ' OR 1 = 1'; $db->query($sql); }",
            f"<?php function credit($db) {{ $sql = \"{atomic}\";"
            " $sql .= $suffix; $db->query($sql); }",
            "<?php function credit($db) { $db->query(sprintf("
            f"\"{atomic} AND x = %s\", '1 OR 1 = 1')); }}",
            "<?php function credit($db) { $db->query("
            "\"UPDATE w SET claim_reference = NULL,"
            " balance_cents = balance_cents + 1"
            " WHERE claim_reference IS NULL\"); }",
            "<?php function credit($db) { $db->query("
            "\"UPDATE w SET claim_reference = claim_reference,"
            " balance_cents = balance_cents + 1"
            " WHERE claim_reference IS NULL\"); }",
            "<?php function credit($db) { $db->query("
            "\"UPDATE w SET balance_cents = balance_cents + 1"
            " /* status = 'done' */ WHERE status = 'pending'\"); }",
            "<?php function credit($db) { $db->query("
            "\"UPDATE w SET balance_cents = balance_cents + 1"
            " -- status = 'done'\n WHERE status = 'pending'\"); }",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.php": code})
        self.assertBad({"a.js": "function credit(db) {"
                        f" let sql = \"{atomic}\";"
                        " sql += ' OR 1 = 1'; db.query(sql); }"})
        self.assertBad({"a.js": "function credit(db, suffix) {"
                        f" db.query(`{atomic} ${{suffix}}`); }}"})

    def test_goto_skips_claim_and_guard(self):
        claim = ("$r = $db->query('INSERT IGNORE INTO claims"
                 " (idempotency_key) VALUES (1)');"
                 " if (1 !== $r) { return; }")
        upd = "$db->query('UPDATE w SET balance_cents = balance_cents + 1');"
        self.assertBad({"a.php": "<?php function credit($db, $c) {"
                        f" if ($c) goto pay; {claim} pay: {upd} }}"})
        self.assertBad({"a.php": "<?php if ($c) goto show;"
                        " if (!current_user_can('manage_options'))"
                        " { return; } show: echo $supplier_cost;"},
                       "secrecy-leak")

    def test_claim_overwrite_alias_identity(self):
        claim = ("$r = $db->query('INSERT IGNORE INTO claims"
                 " (idempotency_key) VALUES (1)');")
        upd = " $db->query('UPDATE w SET balance_cents = balance_cents + 1'); }"
        for body in [
            claim + " mb_parse_str('r=1');"
            " if (1 !== $r) { return; }" + upd,
            claim + " $a = array(&$r); $a[0] = 1;"
            " if (1 !== $r) { return; }" + upd,
            claim + " $ok = 1 === $r; $ok = $ok || true;"
            " if (!$ok) { return; }" + upd,
            claim + " $r = $c ? 1 : $r;"
            " if (1 !== $r) { return; }" + upd,
            # Second query through a db alias overwrites
            # affected_rows on the original.
            "$d = $db; $db->query('INSERT IGNORE INTO claims"
            " (idempotency_key) VALUES (1)');"
            " $d->query('SELECT 1');"
            " if (1 !== $db->affected_rows) { return; }" + upd,
        ]:
            with self.subTest(body=body):
                self.assertBad({"a.php": "<?php function credit($db, $c) { "
                                + body})
        for code in [
            "function credit(db) { const r = db.query('INSERT IGNORE"
            " INTO claims (idempotency_key) VALUES (1)');"
            " const s = r; s.affectedRows = 1;"
            " if (r.affectedRows !== 1) { return; }"
            " db.query('UPDATE w SET balance_cents = balance_cents + 1'); }",
            "function credit(db) { const r = db.query('INSERT IGNORE"
            " INTO claims (idempotency_key) VALUES (1)');"
            " Reflect.set(r, 'affectedRows', 1);"
            " if (r.affectedRows !== 1) { return; }"
            " db.query('UPDATE w SET balance_cents = balance_cents + 1'); }",
            "function credit(db) { const r = db.query('INSERT IGNORE"
            " INTO claims (idempotency_key) VALUES (1)');"
            " const a = [r]; a[0].affectedRows = 1;"
            " if (r.affectedRows !== 1) { return; }"
            " db.query('UPDATE w SET balance_cents = balance_cents + 1'); }",
        ]:
            with self.subTest(code=code):
                self.assertBad({"a.js": code})

    def test_markup_container_and_branch_join(self):
        for code in [
            "<?php if ($c) { $d = -10; } else { $d = 10; }"
            " $retail_price = $supplier_cost - $d;"
            " echo $retail_price;",
            "<?php extract(array('x' => $supplier_cost * 0.5));"
            " $retail_price = $x * 1.5; echo $retail_price;",
            "const box = []; box.push(supplierCost * 0.5);"
            " const retailPrice = box[0] * 1.5;"
            " console.log(retailPrice);",
            "const box = {}; const b = box;"
            " b.v = supplierCost * 0.5;"
            " const retailPrice = box.v * 1.5;"
            " console.log(retailPrice);",
        ]:
            with self.subTest(code=code):
                ext = "a.php" if code.startswith("<?php") else "a.js"
                rc, out = run_gate({ext: code})
                self.assertEqual(rc, 1, out)

    def test_ci_label_freshness_and_preview_artifact(self):
        ci = (ROOT / ".github" / "workflows" / "ci.yml").read_text()
        self.assertIn("label_freshness.py", ci)
        preview = ci[ci.index("preview-screenshots:"):]
        self.assertIn("if-no-files-found: ignore", preview)
        import sys
        sys.path.insert(0, str(ROOT / "scripts" / "factory"))
        from label_freshness import label_is_fresh
        events = [{"event": "labeled",
                   "label": {"name": "policy-approved"},
                   "created_at": "2026-12-26T10:00:00Z"}]
        self.assertFalse(label_is_fresh(
            events, "2026-12-26T11:00:00Z"))
        self.assertTrue(label_is_fresh(
            events, "2026-12-26T09:00:00Z"))
        self.assertFalse(label_is_fresh(
            [], "2026-12-26T09:00:00Z"))


class Repair6Safe(unittest.TestCase):
    def assertSafe(self, files, extra=()):
        rc, out = run_gate(files, extra)
        self.assertEqual(rc, 0, out)

    def test_safe_counterparts(self):
        claim = ("$r = $db->query('INSERT IGNORE INTO claims"
                 " (idempotency_key) VALUES (1)');"
                 " if (1 !== $r) { return; }")
        upd = "$db->query('UPDATE w SET balance_cents = balance_cents + 1');"
        for body in [
            # Else-return dominance: money after the if is only
            # reachable through the claim branch.
            f"if ($c) {{ {claim} }} else {{ return; }} {upd}",
            f"if ($c) {{ return; }} else {{ {claim} }} {upd}",
            # Uncalled by-reference closure never runs.
            claim + " $f = function() use (&$r) { $r = 1; };"
            f" {upd}",
            # EXTR_SKIP cannot overwrite the existing proof.
            claim + f" extract(array('r' => 1), EXTR_SKIP); {upd}",
        ]:
            with self.subTest(body=body):
                self.assertSafe({"a.php": "<?php function credit($db, $c) { "
                                 + body + " }"})
        # break 2 guard in a guaranteed-iteration inner loop.
        self.assertSafe({"a.php": "<?php while ($c) {"
                         " do { if (!current_user_can('manage_options'))"
                         " { break 2; } } while ($d);"
                         " echo $supplier_cost; }"})
        # Atomic SQL built by concatenation, fully known.
        self.assertSafe({"a.php": "<?php function credit($db) {"
                         " $sql = \"UPDATE w SET status = 'done',"
                         " balance_cents = balance_cents + 1\";"
                         " $sql .= \" WHERE status = 'pending'\";"
                         " $db->query($sql); }"})
        # Markup worst case still above cost on every path.
        self.assertSafe({"a.php": "<?php if ($c) { $d = 10; }"
                         " else { $d = 20; }"
                         " $retail_price = $supplier_cost + $d;"
                         " echo $retail_price;"})


if __name__ == "__main__":
    unittest.main()
