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
                                  "'INSERT IGNORE INTO claims (idempotency_key)"
                                  " VALUES (%s)'); $wpdb->query("
                                  "'UPDATE w SET balance_cents = balance_cents"
                                  " + %d'); }"})
        rc, out = run_gate({"wallet.php": "<?php echo 'ok';"})
        self.assertEqual(rc, 1, out)
        self.assertIn("money-path-needs-policy", out)
        self.assertSafe({"wallet.php": "<?php echo 'ok';"},
                        extra=("--policy-approved",))

    def test_main_tree_full_scan_judges_every_function(self):
        # Repair2: a full scan with no changed list judges
        # idempotency in every function. It finds exactly one
        # pre-existing finding: the Story 10 concurrency proof
        # chilly_db_proof() debits before any idempotency claim.
        # Fixing wp-content money code is a separate money-path
        # story; this gate story does not waive it by name.
        proc = subprocess.run(["node", str(GATE)], capture_output=True,
                              text=True, cwd=ROOT)
        self.assertEqual(proc.returncode, 1, proc.stdout + proc.stderr)
        self.assertIn("chilly_db_proof", proc.stdout)
        self.assertIn("non-idempotent-money", proc.stdout)
        self.assertEqual(proc.stdout.count("[non-idempotent-money]"), 1,
                         proc.stdout)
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
        rc, out = run_gate({"a.ts": "console.log('ok');"},
                           extra=("--policy-approved",))
        self.assertEqual(rc, 0, out)
        # local_ci verifies gate deps instead of trusting node_modules.
        local_ci = (ROOT / "scripts" / "local_ci.sh").read_text()
        self.assertIn("npm ci", local_ci)
        self.assertIn("gate dependency mismatch", local_ci)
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
            " $db->query('INSERT IGNORE INTO claims"
            " (idempotency_key) VALUES (1)');"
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


if __name__ == "__main__":
    unittest.main()
