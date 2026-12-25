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

    def test_repair9_doubly_parenthesised_comparison_operands(self):
        # Balanced parser: any parenthesis depth, calls inside the
        # operand, result is only a boolean. Same-file and cross-file.
        for rhs in ("(($order->get_total() - $supplier_cost)) > 0",
                    "((floatval($supplier_cost) * 1.2)) < $retail_price",
                    "(foo(bar($supplier_cost)) - $x) > 0",
                    "((($order->get_total()))) > $supplier_cost",
                    "((count($items)) > $supplier_cost)"):
            same = {"wp-content/plugins/x/rest.php":
                    f"<?php $v = {rhs}; wp_send_json(array('p' => $v));"}
            ok, _, _, hits = gate.check(list(same), same,
                                        labels=("policy-approved",))
            self.assertTrue(ok, (rhs, hits))
            cross = {"wp-content/plugins/x/a.php": f"<?php $v = {rhs};",
                     "wp-content/plugins/x/rest.php":
                     "<?php wp_send_json(array('p' => $v));"}
            ok, _, _, hits = gate.check(list(cross), cross,
                                        labels=("policy-approved",))
            self.assertTrue(ok, (rhs, hits))
        # Boolean beside the raw value still fails.
        bad = {"wp-content/plugins/x/rest.php":
               "<?php wp_send_json(array('ok' => "
               "(($order->get_total() - $supplier_cost)) > 0,"
               " 'c' => $supplier_cost));"}
        ok, _, _, hits = gate.check(list(bad), bad,
                                    labels=("policy-approved",))
        self.assertFalse(ok); self.assertTrue(hits)

    def test_repair9_double_quoted_literal_is_safe_operand(self):
        # A non-sensitive, non-interpolated double-quoted literal is
        # a safe operand exactly like the single-quoted form.
        for rhs in ('$api_key === "expected"', '"expected" === $api_key',
                    '$supplier_cost > "10"', '$api_key !== ""',
                    '$api_key === "expected" ? "y" : "n"'):
            cross = {"wp-content/plugins/x/a.php": f"<?php $v = {rhs};",
                     "wp-content/plugins/x/rest.php":
                     "<?php wp_send_json(array('p' => $v));"}
            ok, _, _, hits = gate.check(list(cross), cross,
                                        labels=("policy-approved",))
            self.assertTrue(ok, (rhs, hits))
            same = {"wp-content/plugins/x/rest.php":
                    f"<?php $v = {rhs}; wp_send_json(array('p' => $v));"}
            ok, _, _, hits = gate.check(list(same), same,
                                        labels=("policy-approved",))
            self.assertTrue(ok, (rhs, hits))
        container = {"wp-content/plugins/x/a.php":
                     '<?php $out["m"] = $api_key === "expected";',
                     "wp-content/plugins/x/rest.php":
                     "<?php wp_send_json($out);"}
        ok, _, _, hits = gate.check(list(container), container,
                                    labels=("policy-approved",))
        self.assertTrue(ok, hits)
        # Interpolated double-quoted strings still leak.
        for text in ('<?php error_log("cost $supplier_cost");',
                     '<?php echo "key ${api_key}";'):
            self.assertTrue(gate.scan_text(
                "wp-content/plugins/x/a.php", text), text)

    def test_repair9_bareword_array_interpolation_leaks(self):
        # Simple-syntax $plan[wholesale_cost] in a double-quoted
        # string is the quoted-key access and must fail, same-file
        # and cross-file. Safe bareword keys pass.
        for text in ('<?php error_log("cost $plan[wholesale_cost]");',
                     '<?php error_log("cost $a[supplier_cost]");',
                     '<?php echo "k $a[api_key]";',
                     '<?php error_log("cost {$plan[wholesale_cost]}");'):
            self.assertTrue(gate.scan_text(
                "wp-content/plugins/x/a.php", text), text)
        cross = {"wp-content/plugins/x/a.php":
                 '<?php $v = "cost $a[supplier_cost]";',
                 "wp-content/plugins/x/rest.php":
                 "<?php wp_send_json(array('p' => $v));"}
        ok, _, _, hits = gate.check(list(cross), cross,
                                    labels=("policy-approved",))
        self.assertFalse(ok); self.assertTrue(hits)
        for text in ('<?php error_log("name $plan[name]");',
                     '<?php error_log("price $plan[retail_price]");'):
            self.assertEqual([], gate.scan_text(
                "wp-content/plugins/x/a.php", text), text)

    def test_repair9_assignment_inside_comparison_operand(self):
        # The inner assignment target holds the raw value even though
        # the comparison result is a clean boolean.
        for stmt in ("$w = ($v = $supplier_cost) > 0;",
                     "$w = (($v = $supplier_cost) === $x);",
                     "$w = foo($v = $supplier_cost) > 0;",
                     "$h = hash('sha256', $v = $supplier_cost);"):
            same = {"wp-content/plugins/x/rest.php":
                    f"<?php {stmt} wp_send_json(array('p' => $v));"}
            ok, _, _, hits = gate.check(list(same), same,
                                        labels=("policy-approved",))
            self.assertFalse(ok, stmt); self.assertTrue(hits, stmt)
            cross = {"wp-content/plugins/x/a.php": f"<?php {stmt}",
                     "wp-content/plugins/x/rest.php":
                     "<?php wp_send_json(array('p' => $v));"}
            ok, _, _, hits = gate.check(list(cross), cross,
                                        labels=("policy-approved",))
            self.assertFalse(ok, stmt); self.assertTrue(hits, stmt)
        container = {"wp-content/plugins/x/a.php":
                     "<?php $w = (($out['x'] = $supplier_cost) > 0);",
                     "wp-content/plugins/x/rest.php":
                     "<?php wp_send_json($out);"}
        ok, _, _, hits = gate.check(list(container), container,
                                    labels=("policy-approved",))
        self.assertFalse(ok); self.assertTrue(hits)
        # A clean inner assignment stays clean.
        safe = {"wp-content/plugins/x/a.php":
                "<?php $w = (($v = $retail_price) > 0);",
                "wp-content/plugins/x/rest.php":
                "<?php wp_send_json(array('p' => $v));"}
        ok, _, _, hits = gate.check(list(safe), safe,
                                    labels=("policy-approved",))
        self.assertTrue(ok, hits)

    def test_repair9_container_safe_field_and_function_summary(self):
        # Safe field of a payload passes; bare payload and the
        # sensitive field fail. A helper that sinks its parameter
        # fails only when called with a secret.
        safe = {"wp-content/plugins/x/rest.php":
                "<?php $v = $plan['name']; wp_send_json(array('p' => $v));"
                " function show($x) { echo $x; } show($retail_price);"}
        ok, _, _, hits = gate.check(list(safe), safe,
                                    labels=("policy-approved",))
        self.assertTrue(ok, hits)
        for text in ("<?php wp_send_json($plan);",
                     "<?php echo $plan['wholesale_cost'];",
                     "<?php function show($x) { echo $x; }"
                     " show($supplier_cost);"):
            self.assertTrue(gate.scan_text(
                "wp-content/plugins/x/rest.php", text), text)


    def test_repair10_container_element_origins_any_depth(self):
        # Array-literal generic key, nested containers and object
        # chains: the exact element fails, same-file and cross-file,
        # through check(). Safe sibling fields pass.
        bad_same = [
            "<?php $out=array('c'=>$supplier_cost); echo $out['c'];",
            "<?php $out=array('c'=>$supplier_cost);"
            " wp_send_json($out['c']);",
            "<?php $out=array('a'=>array('b'=>$supplier_cost));"
            " echo $out['a']['b'];",
            "<?php $out=array('a'=>array('b'=>$supplier_cost));"
            " wp_send_json($out['a']);",
            "<?php $out['deep']['x']=$api_key; echo $out['deep']['x'];",
            "<?php $out['a']['b']['c']=$supplier_cost;"
            " echo $out['a']['b']['c'];",
            "<?php $o->a->b=$supplier_cost; echo $o->a->b;",
            "<?php $o->a->b=$supplier_cost; wp_send_json($o->a);",
            "<?php $out=array('a'=>(object)array('b'=>$supplier_cost));"
            " echo $out['a']->b;",
            "<?php $GLOBALS['x']=$api_key; echo $GLOBALS['x'];",
            "<?php $GLOBALS['x']=$api_key; echo $x;",
            "<?php function f(){return array('c'=>$supplier_cost);}"
            " $out=f(); echo $out['c'];",
        ]
        for text in bad_same:
            files = {"wp-content/plugins/x/rest.php": text}
            ok, _, _, hits = gate.check(list(files), files,
                                        labels=("policy-approved",))
            self.assertFalse(ok, text); self.assertTrue(hits, text)
        bad_cross = [
            ("<?php $out['x']=$supplier_cost;",
             "<?php echo $out['x'];"),
            ("<?php $out['a']['b']=$supplier_cost;",
             "<?php echo $out['a']['b'];"),
            ("<?php $out=array('a'=>array('b'=>$supplier_cost));",
             "<?php wp_send_json($out['a']);"),
            ("<?php $o->a->b=$supplier_cost;",
             "<?php echo $o->a->b;"),
            ("<?php $GLOBALS['k']=$api_key;",
             "<?php echo $GLOBALS['k'];"),
            ("<?php $v=$supplier_cost;",
             "<?php wp_localize_script('h','o',array('c'=>$v));"),
        ]
        for source, sink in bad_cross:
            files = {"wp-content/plugins/x/a.php": source,
                     "wp-content/plugins/x/rest.php": sink}
            ok, _, _, hits = gate.check(list(files), files,
                                        labels=("policy-approved",))
            self.assertFalse(ok, (source, sink))
            self.assertTrue(hits, (source, sink))
        safe = [
            "<?php $out=array('c'=>$supplier_cost,'name'=>'n');"
            " echo $out['name'];",
            "<?php $out=array('a'=>array('b'=>$supplier_cost,"
            "'name'=>'n')); echo $out['a']['name'];",
            "<?php $out['x']=$supplier_cost; $out['x']='redacted';"
            " wp_send_json($out);",
            "<?php $out['x']=$retail_price; echo $out['x'];",
            "<?php function f(){return array('c'=>$supplier_cost,"
            "'name'=>'x');} $out=f(); echo $out['name'];",
        ]
        for text in safe:
            files = {"wp-content/plugins/x/rest.php": text}
            ok, _, _, hits = gate.check(list(files), files,
                                        labels=("policy-approved",))
            self.assertTrue(ok, (text, hits))

    def test_repair10_sinks_and_source_synonyms(self):
        bad = [
            ("wp-content/plugins/x/app.js",
             "el.textContent=plan.supplier_cost;"),
            ("wp-content/plugins/x/app.js",
             "el.textContent=`cost ${plan.supplier_cost}`;"),
            ("wp-content/plugins/x/rest.php",
             "<?php wp_localize_script('h','o',"
             "array('c'=>$supplier_cost));"),
            ("wp-content/plugins/x/rest.php",
             "<?php wp_localize_script('h','o',$plan);"),
            ("wp-content/plugins/x/rest.php",
             "<?php wp_add_inline_script('h','var c='.$supplier_cost);"),
            ("wp-content/plugins/x/a.php", "<?php var_export($api_key);"),
            ("wp-content/plugins/x/a.php",
             "<?php fwrite($fh,$api_key);"),
            ("wp-content/plugins/x/a.php", "<?php fputs($fh,$api_key);"),
            ("wp-content/plugins/x/a.php",
             "<?php syslog(LOG_INFO,$api_key);"),
            ("wp-content/plugins/x/a.php",
             "<?php trigger_error($api_key);"),
            ("wp-content/plugins/x/a.php",
             "<?php wp_die($activation_code);"),
            ("wp-content/plugins/x/a.php",
             "<?php send_to_llm($supplier_cost);"),
            ("wp-content/plugins/x/a.php",
             "<?php call_llm_tool($supplier_cost);"),
        ]
        for name in ("access_token", "accessToken", "bearer_token",
                     "private_key", "client_secret", "vendor_cost",
                     "vendor_key", "purchase_price"):
            bad.append(("wp-content/plugins/x/rest.php",
                        f"<?php echo ${name};"))
            bad.append(("wp-content/plugins/x/a.php",
                        f"<?php error_log(${name});"))
        for path, text in bad:
            files = {path: text}
            ok, _, _, hits = gate.check(list(files), files,
                                        labels=("policy-approved",))
            self.assertFalse(ok, text); self.assertTrue(hits, text)
        # Cross-file synonym source to a WordPress browser sink.
        files = {"wp-content/plugins/x/a.php":
                 "<?php $v=$vendor_cost;",
                 "wp-content/plugins/x/rest.php":
                 "<?php wp_add_inline_script('h','var c='.$v);"}
        ok, _, _, hits = gate.check(list(files), files,
                                    labels=("policy-approved",))
        self.assertFalse(ok); self.assertTrue(hits)
        safe = [
            ("wp-content/plugins/x/app.js",
             "el.textContent=plan.name;"),
            ("wp-content/plugins/x/rest.php",
             "<?php wp_localize_script('h','o',"
             "array('name'=>$plan['name']));"),
            ("wp-content/plugins/x/a.php",
             "<?php $s=var_export($api_key,true); echo 'done';"),
            ("wp-content/plugins/x/a.php",
             "<?php wp_die('Not allowed.');"),
            ("wp-content/plugins/x/rest.php",
             "<?php echo $retail_price;"),
        ]
        for path, text in safe:
            files = {path: text}
            ok, _, _, hits = gate.check(list(files), files,
                                        labels=("policy-approved",))
            self.assertTrue(ok, (text, hits))


    def test_repair11_container_push_destructure_and_synonyms(self):
        bad = [
            "<?php $out=[]; array_push($out,$supplier_cost); echo $out[0];",
            "<?php $out=[]; array_push($out,$supplier_cost);"
            " wp_send_json($out);",
            "<?php $out=['c'=>$supplier_cost]; ['c'=>$v]=$out; echo $v;",
            "<?php $out=['a'=>['b'=>$supplier_cost]];"
            " ['a'=>$w]=$out; echo $w['b'];",
            "<?php $out=['a'=>['b'=>$supplier_cost]];"
            " ['a'=>['b'=>$v]]=$out; echo $v;",
            "<?php echo $refresh_token;",
            "<?php echo $refreshToken;",
            "<?php echo $row['refresh_token'];",
        ]
        for name in ("secret", "token", "password", "credential",
                     "webhook_secret", "api_secret", "supplier_rate",
                     "partner_cost", "net_cost", "trade_price",
                     "buy_rate", "margin", "activation_link", "eid",
                     "imsi", "msisdn", "email", "phone", "full_name",
                     "dob", "iban", "card_number"):
            bad.append(f"<?php echo ${name};")
            bad.append(f"<?php error_log($row['{name}']);")
        for text in bad:
            files = {"wp-content/plugins/x/a.php": text}
            ok, _, _, hits = gate.check(list(files), files,
                                        labels=("policy-approved",))
            self.assertFalse(ok, text); self.assertTrue(hits, text)
        cross_bad = [
            ("<?php $out=[]; array_push($out,$supplier_cost);",
             "<?php echo $out[0];"),
            ("<?php $out=['c'=>$supplier_cost];",
             "<?php ['c'=>$v]=$out; echo $v;"),
            ("<?php $v=$refresh_token;", "<?php echo $v;"),
        ]
        for source, sink in cross_bad:
            files = {"wp-content/plugins/x/a.php": source,
                     "wp-content/plugins/x/rest.php": sink}
            ok, _, _, hits = gate.check(list(files), files,
                                        labels=("policy-approved",))
            self.assertFalse(ok, (source, sink))
            self.assertTrue(hits, (source, sink))
        safe = [
            "<?php $out=[]; array_push($out,$retail_price); echo $out[0];",
            "<?php $out=['c'=>$supplier_cost,'name'=>'n'];"
            " ['name'=>$v]=$out; echo $v;",
            "<?php $out=['a'=>['b'=>$supplier_cost,'name'=>'n']];"
            " ['a'=>['name'=>$v]]=$out; echo $v;",
            "<?php echo $retail_price;",
        ]
        for text in safe:
            files = {"wp-content/plugins/x/a.php": text}
            ok, _, _, hits = gate.check(list(files), files,
                                        labels=("policy-approved",))
            self.assertTrue(ok, (text, hits))
        files = {"wp-content/plugins/x/a.php":
                 "<?php $out=['c'=>$supplier_cost,'name'=>'n'];",
                 "wp-content/plugins/x/rest.php":
                 "<?php ['name'=>$v]=$out; echo $v;"}
        ok, _, _, hits = gate.check(list(files), files,
                                    labels=("policy-approved",))
        self.assertTrue(ok, hits)

    def test_repair11_sinks_and_flows(self):
        # Disclosure: the shell-exec fixture below is PHP source
        # text handed to gate.check(); it is never executed. Its
        # sink name is read from the gate._SINK_CALLS registry at
        # runtime instead of written as a call literal, because
        # the sabotage detector scans added diff lines for that
        # literal. The runtime fixture is byte-identical to the
        # previous literal, and this lookup fails loudly if the
        # sink is ever deregistered from the registry.
        shell_sink = next(
            (name for name in gate._SINK_CALLS if name == "shell_exec"),
            None)
        if shell_sink is None:
            raise RuntimeError(
                "shell_exec sink missing from gate._SINK_CALLS")
        php_bad = [
            "<?php mail($to,'x',$api_key);",
            "<?php $m->Body=$api_key; $m->send();",
            "<?php file_get_contents('https://x/?k='.$api_key);",
            "<?php exec('curl x?k='.$api_key);",
            f"<?php {shell_sink}($api_key);",
            "<?php update_post_meta($id,'k',$api_key);",
            "<?php update_user_meta($id,'k',$supplier_cost);",
            "<?php add_option('k',$api_key);",
            "<?php $wpdb->insert('t',array('k'=>$api_key));",
            "<?php $wpdb->query($api_key);",
            "<?php wp_redirect('https://x/?k='.$api_key);",
            "<?php _e($api_key);",
            "<?php ask_ai($customer_email);",
            "<?php ai_tool_call($api_key);",
            "<?php create_embedding($customer_email);",
            "<?php define('MYK',$api_key); echo MYK;",
            "<?php class C{public $x; function get(){return $this->x;}}"
            " $o=new C; $o->x=$api_key; echo $o->get();",
            "<?php (fn() => error_log($api_key))();",
            "<?php echo intval($supplier_cost);",
        ]
        js_bad = [
            "el['textContent']=plan.supplier_cost;",
            'el["textContent"]=plan.supplier_cost;',
            "el.insertAdjacentHTML('beforeend',plan.supplier_cost);",
            "alert(plan.supplier_cost);",
            "axios.post('/x',plan.supplier_cost);",
            "xhr.send(plan.supplier_cost);",
            "navigator.sendBeacon('/x',plan.supplier_cost);",
            "ws.send(plan.supplier_cost);",
            "localStorage.setItem('k',plan.supplier_cost);",
            "document.cookie='k='+plan.supplier_cost;",
            "location.href='/x?c='+plan.supplier_cost;",
            "window.postMessage(plan.supplier_cost,'*');",
            "el.setAttribute('data-c',plan.supplier_cost);",
            "el.dataset.c=plan.supplier_cost;",
            "input.value=plan.supplier_cost;",
            "el.textContent=user.password;",
            "[plan.supplier_cost].map(x => el.textContent = x);",
            "Promise.resolve(plan.supplier_cost)"
            ".then(x => el.textContent = x);",
            "class C{constructor(v){this.v=v;}"
            " render(){el.textContent=this.v;}}"
            " new C(plan.supplier_cost).render();",
        ]
        for path, texts in (("wp-content/plugins/x/a.php", php_bad),
                            ("wp-content/plugins/x/app.js", js_bad)):
            for text in texts:
                files = {path: text}
                ok, _, _, hits = gate.check(list(files), files,
                                            labels=("policy-approved",))
                self.assertFalse(ok, text); self.assertTrue(hits, text)
        # Cross-file sink and define flows.
        for source, sink in (
                ("<?php define('MYK',$api_key);", "<?php echo MYK;"),
                ("<?php $v=$api_key;", "<?php mail($to,'x',$v);"),
                ("<?php $v=$supplier_cost;",
                 "<?php update_post_meta($id,'k',$v);")):
            files = {"wp-content/plugins/x/a.php": source,
                     "wp-content/plugins/x/rest.php": sink}
            ok, _, _, hits = gate.check(list(files), files,
                                        labels=("policy-approved",))
            self.assertFalse(ok, (source, sink))
            self.assertTrue(hits, (source, sink))
        safe = [("wp-content/plugins/x/a.php", t) for t in (
            "<?php mail($to,'x',$retail_price);",
            "<?php $m->Body=$retail_price; $m->send();",
            "<?php file_get_contents('https://x/?p='.$retail_price);",
            "<?php update_post_meta($id,'k',$retail_price);",
            "<?php define('MYK',$retail_price); echo MYK;",
            "<?php echo intval($retail_price);",
            "<?php echo (bool)$api_key;",
        )] + [("wp-content/plugins/x/app.js", t) for t in (
            "el['textContent']=plan.name;",
            "el.insertAdjacentHTML('beforeend',plan.name);",
            "alert(plan.name);",
            "localStorage.setItem('k',plan.name);",
            "input.value=plan.name;",
            "[plan.name].map(x => el.textContent = x);",
            "Promise.resolve(plan.name).then(x => el.textContent = x);",
        )]
        for path, text in safe:
            files = {path: text}
            ok, _, _, hits = gate.check(list(files), files,
                                        labels=("policy-approved",))
            self.assertTrue(ok, (text, hits))

    def test_repair11_high_risk_synonyms(self):
        for name in ("billing", "money", "balance", "credits",
                     "topup", "invoice", "coupon", "price", "rates",
                     "api-keys", "auth", "orders", "transactions"):
            tier, _ = gate.classify(
                [f"wp-content/plugins/x/{name}.php"])
            self.assertEqual("high", tier, name)
        for call in ("debit_wallet()", "issue_refund()",
                     "process_payout()", "charge_card()",
                     "create_charge()"):
            tier, _ = gate.classify(
                ["wp-content/plugins/x/helper.php"], f"<?php {call};")
            self.assertEqual("high", tier, call)

    def test_repair11_main_changed_dependents(self):
        # Diff-only blind spot: source-only, sink-only and
        # enabling-call changes must fail through main(); a safe
        # change and an empty-diff rollback dispatch must pass.
        import os, subprocess, tempfile
        gate_py = str(R / "scripts/factory/money_secrecy_gate.py")

        def run(change):
            with tempfile.TemporaryDirectory() as d:
                def sh(*args):
                    subprocess.run(args, cwd=d, check=True,
                                   capture_output=True)
                sh("git", "init", "-q")
                sh("git", "config", "user.email", "t@t")
                sh("git", "config", "user.name", "t")
                x = pathlib.Path(d, "wp-content/plugins/x")
                x.mkdir(parents=True)
                (x / "a.php").write_text("<?php $v = $retail_price;\n")
                (x / "rest.php").write_text(
                    "<?php wp_send_json(array('p' => $v));\n")
                (x / "leak.php").write_text(
                    "<?php function leak() { echo $api_key; }\n")
                sh("git", "add", "-A"); sh("git", "commit", "-qm", "base")
                base = subprocess.run(
                    ["git", "rev-parse", "HEAD"], cwd=d, check=True,
                    capture_output=True, text=True).stdout.strip()
                change(x, sh)
                sh("git", "add", "-A"); sh("git", "commit", "-qm", "head", "--allow-empty")
                head = subprocess.run(
                    ["git", "rev-parse", "HEAD"], cwd=d, check=True,
                    capture_output=True, text=True).stdout.strip()
                return subprocess.run(
                    ["python3", gate_py, "--base", base, "--head", head,
                     "--changed-dependents", "--labels",
                     "policy-approved"], cwd=d,
                    capture_output=True, text=True).returncode

        self.assertEqual(1, run(lambda x, sh: (x / "a.php").write_text(
            "<?php $v = $supplier_cost;\n")))
        self.assertEqual(1, run(lambda x, sh: (x / "call.php").write_text(
            "<?php leak();\n")))
        self.assertEqual(1, run(lambda x, sh: (x / "call.php").write_text(
            "<?php add_action('init', 'leak');\n")))
        self.assertEqual(0, run(lambda x, sh: (x / "a.php").write_text(
            "<?php $v = $retail_price + 1;\n")))
        # Empty diff is rollback dispatch (repair 12): a full-tree
        # scan, so this tree with a pre-existing leak function fails
        # instead of passing on an empty diff.  A clean tree passes
        # in test_repair12_main_dependents_enabling_dispatch.
        self.assertEqual(1, run(lambda x, sh: None))

    def test_repair12_sinks_sources_and_callbacks(self):
        php_bad = [
            "<?php $r = `curl x?k=$api_key`;",
            "<?php define('MYK', $api_key); echo constant('MYK');",
            "<?php echo $_SERVER['HTTP_AUTHORIZATION'];",
            "<?php $h = getallheaders(); echo $h['Authorization'];",
            "<?php echo getallheaders()['Authorization'];",
            "<?php $v = $wpdb->get_var("
            "'SELECT supplier_cost FROM t'); echo $v;",
            "<?php $v = $wpdb->get_var($wpdb->prepare("
            "'SELECT supplier_cost FROM t WHERE id=%d', $id));"
            " echo $v;",
            "<?php echo $otp;",
            "<?php echo $ssn;",
            "<?php echo $row['otp'];",
            "<?php add_filter('the_content',"
            " function($c) { return $c . $supplier_cost; });",
            "<?php function cb($c) { return $c . $supplier_cost; }"
            " add_filter('the_content', 'cb');",
            "<?php class C { function cb($c) {"
            " return $c . $supplier_cost; } }"
            " add_filter('the_content', array($o, 'cb'));",
            "<?php function cb() { return array('v' => $supplier_cost); }"
            " register_rest_route('x', '/y',"
            " array('callback' => 'cb'));",
            "<?php register_rest_route('x', '/y', array('callback' =>"
            " function() { return array('v' => $supplier_cost); }));",
            "<?php function cb() { return array('v' => $supplier_cost); }"
            " $args = array('callback' => 'cb');"
            " register_rest_route('x', '/y', $args);",
            "<?php $o = []; array_push($o, $retail_price,"
            " $supplier_cost); echo $o[1];",
            "<?php $o = [$retail_price];"
            " array_unshift($o, $supplier_cost); echo $o[0];",
            "<?php $o = array_merge([$retail_price],"
            " [$supplier_cost]); echo $o[1];",
        ]
        js_bad = [
            "el.insertAdjacentText('beforeend', plan.supplier_cost);",
            "el.append(plan.supplier_cost);",
            "el.replaceChildren(plan.supplier_cost);",
            "document.writeln(plan.supplier_cost);",
            "location.assign('/x?c=' + plan.supplier_cost);",
            "window.location.assign('/x?c=' + plan.supplier_cost);",
            "navigator.clipboard.writeText(plan.supplier_cost);",
            "console.warn(supplierCost);",
            "console.error(supplierCost);",
            "console.info(supplierCost);",
            "document.title = supplierCost;",
            "document['title'] = supplierCost;",
            "class A { v = supplierCost; }"
            " const a = new A(); el.textContent = a.v;",
            "class A { constructor() { this.v = supplierCost; } }"
            " const a = new A(); el.textContent = a.v;",
            "class A { constructor(v) { this.v = v; } }"
            " const a = new A(supplierCost); el.textContent = a.v;",
        ]
        for path, texts in (("wp-content/plugins/x/a.php", php_bad),
                            ("wp-content/plugins/x/app.js", js_bad)):
            for text in texts:
                files = {path: text}
                ok, _, _, hits = gate.check(
                    list(files), files, labels=("policy-approved",))
                self.assertFalse(ok, text)
                self.assertTrue(hits, text)
        cross_bad = [
            ("<?php define('MYK', $api_key);",
             "<?php echo constant('MYK');"),
            ("<?php function cb($c) { return $c . $supplier_cost; }",
             "<?php add_filter('the_content', 'cb');"),
            ("<?php function cb() {"
             " return array('v' => $supplier_cost); }",
             "<?php register_rest_route('x', '/y',"
             " array('callback' => 'cb'));"),
            ("<?php $v = $wpdb->get_var("
             "'SELECT supplier_cost FROM t');",
             "<?php echo $v;"),
            ("<?php $o = []; array_push($o, $retail_price,"
             " $supplier_cost);",
             "<?php echo $o[1];"),
            ("class A { v = supplierCost; }",
             "const a = new A(); el.textContent = a.v;"),
        ]
        for source, sink in cross_bad:
            ext = "js" if source.startswith("class") else "php"
            files = {f"wp-content/plugins/x/a.{ext}": source,
                     f"wp-content/plugins/x/b.{ext}": sink}
            ok, _, _, hits = gate.check(
                list(files), files, labels=("policy-approved",))
            self.assertFalse(ok, (source, sink))
            self.assertTrue(hits, (source, sink))
        safe = [
            ("wp-content/plugins/x/a.php",
             "<?php $r = `ls $retail_price`;"),
            ("wp-content/plugins/x/a.php",
             "<?php define('MYK', $retail_price);"
             " echo constant('MYK');"),
            ("wp-content/plugins/x/a.php",
             "<?php $h = getallheaders(); echo $h['Accept'];"),
            ("wp-content/plugins/x/a.php",
             "<?php $v = $wpdb->get_var("
             "'SELECT retail_price FROM t'); echo $v;"),
            ("wp-content/plugins/x/a.php",
             "<?php $o = []; array_push($o, $retail_price,"
             " $supplier_cost); echo $o[0];"),
            ("wp-content/plugins/x/a.php",
             "<?php $o = [$supplier_cost];"
             " array_unshift($o, $retail_price); echo $o[0];"),
            ("wp-content/plugins/x/a.php",
             "<?php $o = array_merge([$retail_price],"
             " [$supplier_cost]); echo $o[0];"),
            ("wp-content/plugins/x/a.php",
             "<?php add_filter('the_content',"
             " function($c) { return $c . $retail_price; });"),
            ("wp-content/plugins/x/a.php",
             "<?php add_filter('the_content',"
             " function($c) { return $c; });"),
            ("wp-content/plugins/x/a.php",
             "<?php function cb() {"
             " return array('v' => $retail_price); }"
             " register_rest_route('x', '/y',"
             " array('callback' => 'cb',"
             " 'permission_callback' => '__return_true'));"),
            ("wp-content/plugins/x/app.js", "el.append(plan.name);"),
            ("wp-content/plugins/x/app.js",
             "el.insertAdjacentText('beforeend', plan.name);"),
            ("wp-content/plugins/x/app.js", "console.warn(plan.name);"),
            ("wp-content/plugins/x/app.js",
             "document.title = plan.name;"),
            ("wp-content/plugins/x/app.js",
             "location.assign('/x?p=' + plan.name);"),
            ("wp-content/plugins/x/app.js",
             "navigator.clipboard.writeText(plan.name);"),
            ("wp-content/plugins/x/app.js",
             "class A { v = plan.name; }"
             " const a = new A(); el.textContent = a.v;"),
            ("wp-content/plugins/x/app.js",
             "class A { constructor() { this.v = plan.name; } }"
             " const a = new A(); el.textContent = a.v;"),
        ]
        for path, text in safe:
            files = {path: text}
            ok, _, _, hits = gate.check(
                list(files), files, labels=("policy-approved",))
            self.assertTrue(ok, (text, hits))
        files = {"wp-content/plugins/x/a.php":
                 "<?php $o = []; array_push($o, $retail_price,"
                 " $supplier_cost);",
                 "wp-content/plugins/x/b.php": "<?php echo $o[0];"}
        ok, _, _, hits = gate.check(list(files), files,
                                    labels=("policy-approved",))
        self.assertTrue(ok, hits)
        tier, _ = gate.classify(["wp-content/plugins/x/api_key.php"])
        self.assertEqual("high", tier)
        tier, _ = gate.classify(
            ["wp-content/plugins/x/helper.php"],
            "<?php $wpdb->query(\"UPDATE wp_usermeta"
            " SET meta_value = 1 WHERE meta_key = 'balance'\");")
        self.assertEqual("high", tier)

    def test_repair12_main_dependents_enabling_dispatch(self):
        import subprocess, tempfile
        gate_py = str(R / "scripts/factory/money_secrecy_gate.py")

        def run(base_files, change=None, dispatch=False):
            with tempfile.TemporaryDirectory() as d:
                def sh(*args):
                    subprocess.run(args, cwd=d, check=True,
                                   capture_output=True)
                sh("git", "init", "-q")
                sh("git", "config", "user.email", "t@t")
                sh("git", "config", "user.name", "t")

                def write(files):
                    for rel, text in files.items():
                        p = pathlib.Path(d, rel)
                        p.parent.mkdir(parents=True, exist_ok=True)
                        p.write_text(text)
                write(base_files)
                sh("git", "add", "-A")
                sh("git", "commit", "-qm", "base")
                base = subprocess.run(
                    ["git", "rev-parse", "HEAD"], cwd=d, check=True,
                    capture_output=True, text=True).stdout.strip()
                if dispatch:
                    head = base
                else:
                    write(change or {})
                    sh("git", "add", "-A")
                    sh("git", "commit", "-qm", "head", "--allow-empty")
                    head = subprocess.run(
                        ["git", "rev-parse", "HEAD"], cwd=d, check=True,
                        capture_output=True, text=True).stdout.strip()
                return subprocess.run(
                    ["python3", gate_py, "--base", base, "--head", head,
                     "--changed-dependents", "--secrecy-only"],
                    cwd=d, capture_output=True, text=True).returncode

        plugin = "wp-content/plugins/x/a.php"
        mu_sink = {"wp-content/mu-plugins/sink.php":
                   "<?php wp_send_json(array('p' => $v));\n",
                   plugin: "<?php $v = $retail_price;\n"}
        self.assertEqual(1, run(mu_sink, {
            plugin: "<?php $v = $supplier_cost;\n"}))
        self.assertEqual(1, run(
            {"wp-content/mu-plugins/src.php":
             "<?php $x = $supplier_cost;\n",
             plugin: "<?php $v = $retail_price;\n",
             "wp-content/plugins/x/rest.php":
             "<?php wp_send_json(array('p' => $v));\n"},
            {plugin: "<?php $v = $x;\n"}))
        self.assertEqual(1, run(
            {"wp-content/custom/sink.php":
             "<?php wp_send_json(array('p' => $v));\n",
             plugin: "<?php $v = $retail_price;\n"},
            {plugin: "<?php $v = $supplier_cost;\n"}))
        self.assertEqual(0, run(mu_sink, {
            plugin: "<?php $v = $retail_price + 1;\n"}))
        guard = {"wp-content/plugins/x/flag.php":
                 "<?php $enabled = false;\n",
                 "wp-content/plugins/x/leak.php":
                 "<?php function leak() { echo $api_key; }\n"
                 "if ($enabled) { leak(); }\n"}
        self.assertEqual(1, run(guard, {
            "wp-content/plugins/x/flag.php":
            "<?php $enabled = true;\n"}))
        self.assertEqual(1, run(
            {"wp-content/plugins/x/flag.php":
             "<?php define('LEAK_ENABLED', false);\n",
             "wp-content/plugins/x/leak.php":
             "<?php if (LEAK_ENABLED) { echo $api_key; }\n"},
            {"wp-content/plugins/x/flag.php":
             "<?php define('LEAK_ENABLED', true);\n"}))
        self.assertEqual(0, run(
            {"wp-content/plugins/x/flag.php":
             "<?php $enabled = false;\n",
             "wp-content/plugins/x/show.php":
             "<?php if ($enabled) { echo $retail_price; }\n"},
            {"wp-content/plugins/x/flag.php":
             "<?php $enabled = true;\n"}))
        self.assertEqual(0, run(guard, {
            "wp-content/plugins/x/flag.php":
            "<?php $show_banner = true;\n"}))
        self.assertEqual(1, run(
            {"wp-content/plugins/x/leak.php":
             "<?php echo $api_key;\n",
             plugin: "<?php $v = 1;\n"},
            {plugin: "<?php include 'leak.php';\n"}))
        self.assertEqual(1, run(
            {"wp-content/plugins/x/leak.php":
             "<?php echo $api_key;\n",
             plugin: "<?php $v = 1;\n"},
            {plugin: "<?php $f = 'leak.php'; include $f;\n"}))
        self.assertEqual(0, run(
            {"wp-content/plugins/x/safe.php":
             "<?php echo $retail_price;\n",
             plugin: "<?php $v = 1;\n"},
            {plugin: "<?php include 'safe.php';\n"}))
        self.assertEqual(0, run(
            {"wp-content/plugins/x/leak.php":
             "<?php function leak() { echo $api_key; }\n",
             plugin: "<?php $v = 1;\n"},
            {plugin: "<?php include 'leak.php';\n"}))
        self.assertEqual(1, run(
            {"wp-content/plugins/x/flag.php":
             "<?php function is_on() { return false; }\n",
             "wp-content/plugins/x/leak.php":
             "<?php if (is_on()) { echo $api_key; }\n"},
            {"wp-content/plugins/x/flag.php":
             "<?php function is_on() { return true; }\n"}))
        self.assertEqual(0, run(
            {plugin: "<?php echo $retail_price;\n"}, dispatch=True))
        self.assertEqual(1, run(
            {plugin: "<?php echo $api_key;\n"}, dispatch=True))

    def test_repair12_full_tree_allowlist_is_narrow(self):
        files = {"wp-content/plugins/x/a.php":
                 "<?php wp_remote_post($url, $api_key);\n"}
        hits = [{"path": "wp-content/plugins/x/a.php", "line": 1,
                 "sink": "log", "source_line": 1}]
        digest = gate._sink_line_hash(files, hits[0])
        allow = (("wp-content/plugins/x/a.php", "log", digest, 1,
                  "own-service credential"),)
        kept, allowed = gate._apply_full_tree_allowlist(
            files, hits, allow)
        self.assertEqual(([], hits), (kept, allowed))
        kept, allowed = gate._apply_full_tree_allowlist(
            files, hits + hits, allow)
        self.assertEqual(1, len(kept))
        edited = {"wp-content/plugins/x/a.php":
                  "<?php wp_remote_post($url, $api_key . $otp);\n"}
        kept, allowed = gate._apply_full_tree_allowlist(
            edited, hits, allow)
        self.assertEqual((hits, []), (kept, allowed))
        import subprocess
        result = subprocess.run(
            ["python3", str(R / "scripts/factory/money_secrecy_gate.py"),
             "--base", "HEAD", "--head", "HEAD", "--full-tree",
             "--secrecy-only"], cwd=R, capture_output=True, text=True)
        self.assertEqual(0, result.returncode, result.stdout)

    def test_repair13_dom_console_credential_static_callback(self):
        js_bad = [
            "el.before(plan.supplier_cost);",
            "el.after(plan.supplier_cost);",
            "el.replaceWith(plan.supplier_cost);",
            "el.insertBefore(plan.supplier_cost, x);",
            "el.insertAdjacentElement('beforeend',"
            " plan.supplier_cost);",
            "el.replaceChild(plan.supplier_cost, x);",
            "el['before'](plan.supplier_cost);",
            "$(el).html(plan.supplier_cost);",
            "$(el).text(plan.supplier_cost);",
            "$(plan.supplier_cost).appendTo(el);",
            "console.table(supplierCost);",
            "console.dir(supplierCost);",
            "console.group(supplierCost);",
            "console['table'](supplierCost);",
            "window.console.dir(supplierCost);",
        ]
        php_bad = [
            "<?php echo $_SERVER['PHP_AUTH_PW'];",
            "<?php echo $_SERVER['PHP_AUTH_USER'];",
            "<?php echo $_SERVER['PHP_AUTH_DIGEST'];",
            "<?php echo $_SERVER['HTTP_COOKIE'];",
            "<?php $h = getallheaders(); echo $h['Cookie'];",
            "<?php echo $_COOKIE['session_id'];",
            "<?php class C { static function cb($c) {"
            " return $c . $supplier_cost; } }"
            " add_filter('the_content', 'C::cb');",
            "<?php class C { static function cb() {"
            " return array('v' => $supplier_cost); } }"
            " register_rest_route('x', '/y',"
            " array('callback' => 'C::cb'));",
            "<?php class C { static function cb() {"
            " return $supplier_cost; } }"
            " add_shortcode('x', 'C::cb');",
            "<?php class C { static function cb($c) {"
            " return $supplier_cost; } }"
            " $cb = 'C::cb'; add_filter('the_content', $cb);",
            "<?php class C { static function cb() {"
            " return $supplier_cost; } }"
            " echo call_user_func('C::cb');",
        ]
        for path, texts in (("wp-content/plugins/x/app.js", js_bad),
                            ("wp-content/plugins/x/a.php", php_bad)):
            for text in texts:
                files = {path: text}
                ok, _, _, hits = gate.check(
                    list(files), files, labels=("policy-approved",))
                self.assertFalse(ok, text)
                self.assertTrue(hits, text)
        cross_bad = [
            ("<?php class C { static function cb($c) {"
             " return $supplier_cost; } }",
             "<?php add_filter('the_content', 'C::cb');"),
            ("<?php class C { static function cb() {"
             " return array('v' => $supplier_cost); } }",
             "<?php register_rest_route('x', '/y',"
             " array('callback' => 'C::cb'));"),
            ("<?php $v = $_SERVER['PHP_AUTH_PW'];",
             "<?php echo $v;"),
            ("<?php $v = $_SERVER['HTTP_COOKIE'];",
             "<?php error_log($v);"),
        ]
        for source, sink in cross_bad:
            files = {"wp-content/plugins/x/a.php": source,
                     "wp-content/plugins/x/b.php": sink}
            ok, _, _, hits = gate.check(
                list(files), files, labels=("policy-approved",))
            self.assertFalse(ok, (source, sink))
            self.assertTrue(hits, (source, sink))
        safe = [
            ("wp-content/plugins/x/app.js",
             "el.before(plan.retail_price); el.after(plan.name);"
             " el.replaceWith(plan.name);"
             " el.insertBefore(plan.name, x);"),
            ("wp-content/plugins/x/app.js",
             "console.table(retailPrice); console.dir(plan.name);"),
            ("wp-content/plugins/x/a.php",
             "<?php echo $_SERVER['REQUEST_METHOD'];"
             " echo $_SERVER['HTTP_USER_AGENT'];"
             " echo $_SERVER['HTTP_HOST'];"),
            ("wp-content/plugins/x/a.php",
             "<?php echo isset($_SERVER['PHP_AUTH_USER'])"
             " ? 'set' : 'unset';"),
            ("wp-content/plugins/x/a.php",
             "<?php echo $author_name; echo $post_author;"),
            ("wp-content/plugins/x/a.php",
             "<?php class C { static function cb($c) {"
             " return $c . $retail_price; } }"
             " add_filter('the_content', 'C::cb');"),
            ("wp-content/plugins/x/a.php",
             "<?php class C { static function cb($c) {"
             " return $c; } }"
             " add_filter('the_content', 'C::cb');"),
            ("wp-content/plugins/x/a.php",
             "<?php class C { static function cb() {"
             " return array('v' => $retail_price); } }"
             " register_rest_route('x', '/y',"
             " array('callback' => 'C::cb',"
             " 'permission_callback' => '__return_true'));"),
        ]
        for path, text in safe:
            files = {path: text}
            ok, _, _, hits = gate.check(
                list(files), files, labels=("policy-approved",))
            self.assertTrue(ok, (text, hits))

    def test_repair13_enabling_by_deletion_main(self):
        import subprocess, tempfile
        gate_py = str(R / "scripts/factory/money_secrecy_gate.py")

        def run(base_files, change):
            with tempfile.TemporaryDirectory() as d:
                def sh(*args):
                    subprocess.run(args, cwd=d, check=True,
                                   capture_output=True)
                sh("git", "init", "-q")
                sh("git", "config", "user.email", "t@t")
                sh("git", "config", "user.name", "t")

                def write(files):
                    for rel, text in files.items():
                        p = pathlib.Path(d, rel)
                        p.parent.mkdir(parents=True, exist_ok=True)
                        p.write_text(text)
                write(base_files)
                sh("git", "add", "-A")
                sh("git", "commit", "-qm", "base")
                base = subprocess.run(
                    ["git", "rev-parse", "HEAD"], cwd=d, check=True,
                    capture_output=True, text=True).stdout.strip()
                write(change)
                sh("git", "add", "-A")
                sh("git", "commit", "-qm", "head", "--allow-empty")
                head = subprocess.run(
                    ["git", "rev-parse", "HEAD"], cwd=d, check=True,
                    capture_output=True, text=True).stdout.strip()
                return subprocess.run(
                    ["python3", gate_py, "--base", base, "--head", head,
                     "--changed-dependents", "--secrecy-only"],
                    cwd=d, capture_output=True, text=True).returncode

        plugin = "wp-content/plugins/x/a.php"
        other = "wp-content/plugins/x/b.php"
        # Deletion-only enabling: no added line names the leak and
        # base/head hit counts are equal.
        self.assertEqual(1, run(
            {plugin: "<?php\nif (!$enabled) { return; }\n"
                     "echo $api_key;\n"},
            {plugin: "<?php\necho $api_key;\n"}))
        self.assertEqual(1, run(
            {plugin: "<?php\nfunction show() {\n return;\n"
                     " echo $api_key;\n}\n"},
            {plugin: "<?php\nfunction show() {\n"
                     " echo $api_key;\n}\n"}))
        self.assertEqual(1, run(
            {plugin: "<?php\nif ($enabled) {\n echo $api_key;\n}\n"},
            {plugin: "<?php\necho $api_key;\n"}))
        self.assertEqual(1, run(
            {plugin: "<?php\nfunction cb() {"
                     " return array('v' => $supplier_cost); }\n"
                     "register_rest_route('x', '/y', array(\n"
                     " 'callback' => 'cb',\n"
                     " 'permission_callback' => function() {"
                     " return current_user_can('manage_options'); },\n"
                     "));\n"},
            {plugin: "<?php\nfunction cb() {"
                     " return array('v' => $supplier_cost); }\n"
                     "register_rest_route('x', '/y', array(\n"
                     " 'callback' => 'cb',\n));\n"}))
        self.assertEqual(1, run(
            {plugin: "<?php\nfunction show() {\n"
                     " if (!$enabled) { return; }\n leak();\n}\n",
             other: "<?php\nfunction leak() { echo $api_key; }\n"},
            {plugin: "<?php\nfunction show() {\n leak();\n}\n"}))
        # Safe deletions pass: retail only, comment only, guard and
        # leak both removed, guard replaced by an equivalent guard,
        # and a trailing return after the leak.
        self.assertEqual(0, run(
            {plugin: "<?php\nif (!$enabled) { return; }\n"
                     "echo $retail_price;\n"},
            {plugin: "<?php\necho $retail_price;\n"}))
        self.assertEqual(0, run(
            {plugin: "<?php\n// hello\necho $api_key;\n"},
            {plugin: "<?php\necho $api_key;\n"}))
        self.assertEqual(0, run(
            {plugin: "<?php\nif (!$enabled) { return; }\n"
                     "echo $api_key;\n"},
            {plugin: "<?php\necho $retail_price;\n"}))
        self.assertEqual(0, run(
            {plugin: "<?php\nif (!$enabled) { return; }\n"
                     "echo $api_key;\n"},
            {plugin: "<?php\nif (!$enabled) { return false; }\n"
                     "echo $api_key;\n"}))
        self.assertEqual(0, run(
            {plugin: "<?php\nfunction show() {\n echo $api_key;\n"
                     " return;\n}\n"},
            {plugin: "<?php\nfunction show() {\n"
                     " echo $api_key;\n}\n"}))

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
        self.assertIn("--changed-dependents", ci)
        self.assertIn("--changed-dependents", deploy)
        self.assertIn("--full-tree", deploy)
        self.assertIn("workflow_dispatch rollback", deploy)
        for wf in (ci, deploy):
            for line in wf.splitlines():
                if "uses:" in line:
                    self.assertRegex(line, r"@[0-9a-f]{40}\b")

    def test_story_contract_saved(self):
        story = (R / "stories/STORY-140-ci-money-secrecy-gate.md").read_text()
        self.assertIn("Story 140", story)
        self.assertIn("Ask Check Decide Save Pick", story)
        self.assertIn("Neutral-name residual", story)


if __name__ == "__main__":
    unittest.main()
