import pathlib, shutil, subprocess, unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
CORE_PATH = ROOT / "wp-content/plugins/example-hello-v2/src/CheckoutBookingBridge.php"
CORE = CORE_PATH.read_text() if CORE_PATH.exists() else ""
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
STORY = (ROOT / "stories/STORY-166-checkout-booking-bridge.md").read_text()
PHP = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")


def php(code):
    return subprocess.run([PHP, "-r", code], capture_output=True, text=True, cwd=ROOT)


class T(unittest.TestCase):
    def test_price_conversion_and_snapshot_validation(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/CheckoutBookingBridge.php';"
            "use ChillyLean\\CheckoutBookingBridge as B;"
            # Decimal price conversion: exact cents, no coercion.
            "echo 1000 === B::priceCentsFromDecimal('10.00') ? 'p1;' : 'bad;';"
            "echo 1000 === B::priceCentsFromDecimal('10') ? 'p2;' : 'bad;';"
            "echo 1050 === B::priceCentsFromDecimal('10.5') ? 'p3;' : 'bad;';"
            "echo 5 === B::priceCentsFromDecimal('0.05') ? 'p4;' : 'bad;';"
            "echo 1000 === B::priceCentsFromDecimal(10) ? 'p5;' : 'bad;';"
            "echo 0 === B::priceCentsFromDecimal('0.00') ? 'p6;' : 'bad;';"
            "foreach (['10.005', '-1.00', '1,000.00', 'abc', '', '10.', '.5', null, 10.5, true] as $bad) {"
            "  echo null === B::priceCentsFromDecimal($bad) ? 'pinv;' : 'bad;'; }"
            # Snapshot: published USD positive price only.
            "$good = ['product_id' => 42, 'status' => 'publish', 'currency' => 'USD', 'price_cents' => 1000];"
            "echo B::validateProductSnapshot($good)->isOk() ? 'snap;' : 'bad;';"
            "foreach (['draft', 'private', 'trash', 'pending', 'future', ''] as $status) {"
            "  $s = $good; $s['status'] = $status;"
            "  echo 'product_not_published' === B::validateProductSnapshot($s)->error() ? 'unpub;' : 'bad;'; }"
            "$s = $good; $s['currency'] = 'EUR';"
            "echo 'invalid currency' === B::validateProductSnapshot($s)->error() ? 'eur;' : 'bad;';"
            "foreach ([0, -5, '1000', 1000.5, null, true] as $bad) {"
            "  $s = $good; $s['price_cents'] = $bad;"
            "  echo !B::validateProductSnapshot($s)->isOk() ? 'prinv;' : 'bad;'; }"
            "foreach ([0, -1, '42', null] as $bad) {"
            "  $s = $good; $s['product_id'] = $bad;"
            "  echo 'invalid product' === B::validateProductSnapshot($s)->error() ? 'idinv;' : 'bad;'; }"
            "echo 'invalid product' === B::validateProductSnapshot(null)->error() ? 'nullsnap;' : 'bad;';"
            "echo 'invalid product' === B::validateProductSnapshot('x')->error() ? 'strsnap;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "p1;p2;p3;p4;p5;p6;" + "pinv;" * 10 + "snap;" + "unpub;" * 6
            + "eur;" + "prinv;" * 6 + "idinv;" * 4 + "nullsnap;strsnap;",
            r.stderr,
        )

    def test_request_validation_quantity_cap_and_totals(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/CheckoutBookingBridge.php';"
            "use ChillyLean\\CheckoutBookingBridge as B;"
            # The bounded cap is stated in code: 10 per order.
            "echo 10 === B::MAX_QUANTITY ? 'cap;' : 'bad;';"
            "echo B::validateRequest(7001, 7, 42, 2, 2000, 'USD', 'pending')->isOk() ? 'ok;' : 'bad;';"
            "echo B::validateRequest(7001, 7, 42, 10, 10000, 'USD', 'paid-fixture')->isOk() ? 'okcap;' : 'bad;';"
            "foreach ([0, -1, 11, 100, '2', 2.0, true, null] as $bad) {"
            "  echo !B::validateRequest(7001, 7, 42, $bad, 2000, 'USD', 'pending')->isOk() ? 'qinv;' : 'bad;'; }"
            "echo 'quantity overflow' === B::validateRequest(7001, 7, 42, 11, 2000, 'USD', 'pending')->error() ? 'qovf;' : 'bad;';"
            "foreach ([0, -1, '7001', null] as $bad) {"
            "  echo !B::validateRequest($bad, 7, 42, 2, 2000, 'USD', 'pending')->isOk() ? 'oinv;' : 'bad;'; }"
            "foreach ([0, -7, '7', null] as $bad) {"
            "  echo !B::validateRequest(7001, $bad, 42, 2, 2000, 'USD', 'pending')->isOk() ? 'winv;' : 'bad;'; }"
            "foreach ([-1, '2000', 2000.5, null] as $bad) {"
            "  echo !B::validateRequest(7001, 7, 42, 2, $bad, 'USD', 'pending')->isOk() ? 'tinv;' : 'bad;'; }"
            "echo !B::validateRequest(7001, 7, 42, 2, 2000, 'EUR', 'pending')->isOk() ? 'cinv;' : 'bad;';"
            "foreach (['processing', 'completed', 'on-hold', '', null, 1] as $bad) {"
            "  echo !B::validateRequest(7001, 7, 42, 2, 2000, 'USD', $bad)->isOk() ? 'sinv;' : 'bad;'; }"
            # Total is recomputed server-side, never trusted.
            "echo 2000 === B::totalFor(1000, 2)->value() ? 'tot;' : 'bad;';"
            "echo 10000 === B::totalFor(1000, 10)->value() ? 'totcap;' : 'bad;';"
            "echo !B::totalFor(1000, 11)->isOk() ? 'totovf;' : 'bad;';"
            "echo !B::totalFor(0, 2)->isOk() ? 'totzero;' : 'bad;';"
            "echo 'amount overflow' === B::totalFor(PHP_INT_MAX, 2)->error() ? 'totbig;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "cap;ok;okcap;" + "qinv;" * 8 + "qovf;" + "oinv;" * 4 + "winv;" * 4
            + "tinv;" * 4 + "cinv;" + "sinv;" * 6
            + "tot;totcap;totovf;totzero;totbig;",
            r.stderr,
        )

    def test_state_mapping_keys_hash_and_authorisation(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/CheckoutBookingBridge.php';"
            "use ChillyLean\\CheckoutBookingBridge as B;"
            # State mapping reuses existing services only.
            "echo 'hold' === B::actionForState('pending') ? 'hold;' : 'bad;';"
            "echo 'capture' === B::actionForState('paid-fixture') ? 'cap;' : 'bad;';"
            "echo 'cancel' === B::actionForState('cancelled') ? 'can;' : 'bad;';"
            "echo 'refund' === B::actionForState('refunded') ? 'ref;' : 'bad;';"
            "echo '' === B::actionForState('processing') ? 'none;' : 'bad;';"
            # Deterministic per-order keys for every delegate.
            "echo 'story166-bridge-order-7001' === B::bridgeKey(7001) ? 'bk;' : 'bad;';"
            "echo 'story166-capture-order-7001' === B::captureKey(7001) ? 'ck;' : 'bad;';"
            "echo 'story166-cancel-order-7001' === B::cancelKey(7001) ? 'xk;' : 'bad;';"
            "echo 'story166-refund-order-7001' === B::refundKey(7001) ? 'rk;' : 'bad;';"
            # Payload hash binds order, wallet, product,
            # quantity, total, currency and actor, not state.
            "$a = ['order_id' => 7001, 'wallet_user_id' => 7, 'product_id' => 42,"
            "  'quantity' => 2, 'order_total_cents' => 2000, 'order_currency' => 'USD'];"
            "$b = $a; $b['quantity'] = 3;"
            "$c = $a; $c['order_total_cents'] = 1999;"
            "$d = $a; $d['product_id'] = 43;"
            "echo B::payloadHash($a, 7) !== B::payloadHash($b, 7) ? 'hash;' : 'bad;';"
            "echo B::payloadHash($a, 7) !== B::payloadHash($c, 7) ? 'hash2;' : 'bad;';"
            "echo B::payloadHash($a, 7) !== B::payloadHash($d, 7) ? 'hash3;' : 'bad;';"
            "echo B::payloadHash($a, 7) !== B::payloadHash($a, 8) ? 'hash4;' : 'bad;';"
            # Authorisation: owner or admin, never another user.
            "echo B::authorize(7, ['chilly_reseller'], false, 7) ? 'own;' : 'bad;';"
            "echo B::authorize(7, ['customer'], false, 7) ? 'cust;' : 'bad;';"
            "echo B::authorize(1, ['administrator'], true, 7) ? 'adm;' : 'bad;';"
            "echo !B::authorize(8, ['chilly_reseller'], false, 7) ? 'other;' : 'bad;';"
            "echo !B::authorize(0, [], false, 7) ? 'anon;' : 'bad;';"
            "echo !B::authorize(1, ['administrator'], 'yes', 7) ? 'captype;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "hold;cap;can;ref;none;bk;ck;xk;rk;"
            "hash;hash2;hash3;hash4;"
            "own;cust;adm;other;anon;captype;",
            r.stderr,
        )

    def test_replay_action_decision_executed(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/CheckoutBookingBridge.php';"
            "use ChillyLean\\CheckoutBookingBridge as B;"
            "$h = hash('sha256', 'payload'); $other = hash('sha256', 'different');"
            # No stored row: a fresh claim may proceed.
            "echo 'new' === B::replayAction(null, null, $h) ? 'new;' : 'bad;';"
            # Applied row, same payload: return the first booking.
            "echo 'duplicate' === B::replayAction('applied', $h, $h) ? 'dup;' : 'bad;';"
            # Claimed row, same payload (crash before reserve,
            # or after reserve but before the row was marked
            # applied): re-drive and finalise, never refuse.
            "echo 'recover' === B::replayAction('claimed', $h, $h) ? 'rec;' : 'bad;';"
            # Claimed or applied row, different payload: mismatch.
            "echo 'mismatch' === B::replayAction('claimed', $other, $h) ? 'mis;' : 'bad;';"
            "echo 'mismatch' === B::replayAction('applied', $other, $h) ? 'mis2;' : 'bad;';"
            "echo 'mismatch' === B::replayAction('claimed', null, $h) ? 'mis3;' : 'bad;';"
            # Terminal rows are refused, never recovered.
            "echo 'refuse' === B::replayAction('failed', $h, $h) ? 'ref;' : 'bad;';"
            "echo 'refuse' === B::replayAction('unknown-state', $h, $h) ? 'ref2;' : 'bad;';"
            # Concurrent loser, simulated as the sequence of
            # decisions its re-reads produce: while the winner
            # is claimed the loser recovers the first booking
            # instead of failing; once the winner is applied
            # the loser returns the first booking as duplicate.
            "$loser = [B::replayAction('claimed', $h, $h), B::replayAction('applied', $h, $h)];"
            "echo ['recover', 'duplicate'] === $loser ? 'race;' : 'bad;';"
            # A loser with a different payload is a mismatch
            # in both winner states.
            "echo 'mismatch' === B::replayAction('claimed', $h, $other) ? 'racemis;' : 'bad;';"
            "echo 'mismatch' === B::replayAction('applied', $h, $other) ? 'racemis2;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "new;dup;rec;mis;mis2;mis3;ref;ref2;race;racemis;racemis2;",
            r.stderr,
        )

    def test_public_view_redaction(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/CheckoutBookingBridge.php';"
            "use ChillyLean\\CheckoutBookingBridge as B;"
            # The public view is allowlisted and poison-proof.
            "$view = B::publicView(['state' => 'applied', 'action' => 'hold',"
            "  'order_id' => 7001, 'product_id' => 42, 'quantity' => 2,"
            "  'unit_price_cents' => 1000, 'total_cents' => 2000,"
            "  'booking_id' => 9, 'booking_state' => 'reserved', 'reason' => '',"
            "  'secretKey' => 'syn-p1', 'wholesaleCost' => 111,"
            "  'activationCode' => 'syn-p2', 'actor_user_id' => 7]);"
            "$json = json_encode($view);"
            "foreach (['syn-p1', 'syn-p2', 'secretKey', 'wholesaleCost', 'activationCode', 'actor_user_id'] as $needle) {"
            "  echo false === strpos($json, $needle) ? 'redacted;' : 'bad;'; }"
            "echo (['state','action','order_id','product_id','quantity','unit_price_cents','total_cents','booking_id','booking_state','reason']"
            "  === array_keys($view)) ? 'viewkeys;' : 'bad;';"
            "$poison = B::publicView(['state' => 'applied', 'action' => 'syn-p1',"
            "  'order_id' => '7001', 'booking_state' => 'syn-p3', 'reason' => 'syn-p4']);"
            "echo ('' === $poison['action'] && 0 === $poison['order_id']"
            "  && '' === $poison['booking_state'] && '' === $poison['reason']) ? 'poison;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "redacted;" * 6 + "viewkeys;poison;",
            r.stderr,
        )

    def test_schema_bridges_audit_unique_order(self):
        for s in ["SCHEMA_VERSION = 1", "MAX_QUANTITY = 10",
                  "chilly_checkout_bridges", "chilly_checkout_bridge_audit",
                  "UNIQUE KEY order_id (order_id)",
                  "unit_price_cents BIGINT NOT NULL", "total_cents BIGINT NOT NULL",
                  "payload_hash CHAR(64) NOT NULL",
                  "actor_user_id BIGINT UNSIGNED NOT NULL",
                  "chilly_checkout_bridge_schema_version", "dbDelta"]:
            self.assertIn(s, PLUGIN + CORE)

    def test_wp_layer_delegates_and_never_writes_money(self):
        apply_body = PLUGIN.split("function chilly_checkout_bridge_apply(")[1].split(
            "function chilly_checkout_bridge_apply_current_user")[0]
        # Hold delegates to Story 157; capture too; cancel
        # and refund delegate to Story 165.
        self.assertIn("chilly_order_booking_apply(", apply_body)
        self.assertIn("'reserve'", apply_body)
        self.assertIn("bridgeKey", apply_body)
        capture = PLUGIN.split("function chilly_checkout_bridge_capture(")[1].split(
            "function chilly_checkout_bridge_refund_cancel(")[0]
        self.assertIn("chilly_order_booking_apply(", capture)
        self.assertIn("'capture'", capture)
        self.assertIn("captureKey", capture)
        delegate = PLUGIN.split("function chilly_checkout_bridge_refund_cancel(")[1].split(
            "function chilly_checkout_bridge_apply(")[0]
        self.assertIn("chilly_refund_cancel_apply(", delegate)
        self.assertIn("cancelKey", delegate)
        self.assertIn("refundKey", delegate)
        # The bridge never writes a balance or a journal and
        # never triggers provisioning or a supplier call.
        bridge_layer = PLUGIN.split("function chilly_checkout_bridge_tables(")[1].split(
            "function chilly_checkout_bridge_proof(")[0]
        for s in ["INSERT INTO $journals", "INSERT INTO $legs_table",
                  "balance_cents = balance_cents",
                  "chilly_provisioning_worker_run(", "wp_remote"]:
            self.assertNotIn(s, bridge_layer)
        # Replay and racing-claim decisions come from the
        # executed pure core, and a claimed row is recovered
        # by re-driving the Story 157 reserve under the
        # deterministic bridge key, finalising the row only
        # from the claimed state.
        self.assertIn("replayAction", apply_body)
        self.assertIn("chilly_checkout_bridge_recover(", apply_body)
        recover = PLUGIN.split("function chilly_checkout_bridge_recover(")[1].split(
            "function chilly_checkout_bridge_capture(")[0]
        self.assertIn("chilly_order_booking_apply(", recover)
        self.assertIn("'reserve'", recover)
        self.assertIn("bridgeKey", recover)
        self.assertIn("state = 'applied'", recover)
        self.assertIn("state = 'claimed'", recover)
        self.assertIn("booking_failed", recover)
        # The hard claim_not_applied refusal now sits behind
        # the refuse decision only, after the recover branch.
        self.assertLess(apply_body.index("'recover' === $decision"),
                        apply_body.index("claim_not_applied"))
        # Price comes from the real product at bridge time.
        self.assertIn("get_post_status", bridge_layer)
        self.assertIn("wc_get_product", bridge_layer)
        self.assertIn("validateProductSnapshot", bridge_layer)
        self.assertIn("totalFor", bridge_layer)
        self.assertIn("total_mismatch", bridge_layer)
        self.assertIn("product_not_published", bridge_layer)

    def test_audit_append_only_and_no_public_trigger(self):
        self.assertNotIn("register_rest_route", PLUGIN)
        self.assertNotIn("wp_ajax_nopriv", PLUGIN)
        self.assertNotIn("admin_post_chilly_checkout_bridge", PLUGIN)
        self.assertNotRegex(CORE, r"(?i)wp_remote|curl_|payram|ESIMACCESS_SECRET")
        self.assertNotRegex(PLUGIN, r"(?i)(DELETE FROM|UPDATE)\s+\$audit_table[^;]*checkout_bridge")
        boundary = PLUGIN.split(
            "function chilly_checkout_bridge_apply_current_user")[1].split(
            "function chilly_checkout_bridge_proof")[0]
        self.assertIn("wp_get_current_user()", boundary)
        self.assertIn("current_user_can( 'manage_options' )", boundary)

    def test_proof_fixtures_and_smoke(self):
        for s in ["story166-proof-credit", "story166-proof-stock",
                  "data-checkout-bridge-proof", "97000 === $balance",
                  "booking_captured", "product_not_published",
                  "total_mismatch"]:
            self.assertIn(s, PLUGIN)
        for s in ["data-checkout-bridge-proof", "checkoutBridgeProof",
                  'checkoutBridge.held !== "1"', 'checkoutBridge.captured !== "1"',
                  'checkoutBridge.cancelled !== "1"', 'checkoutBridge.refunded !== "1"',
                  'checkoutBridge.duplicate !== "1"', 'checkoutBridge.recovered !== "1"',
                  'checkoutBridge.refused !== "2"',
                  'checkoutBridge.forbidden !== "1"', 'checkoutBridge.invalid !== "3"',
                  'checkoutBridge.mismatch !== "1"', 'checkoutBridge.conservation !== "1"',
                  'checkoutBridge.noprovision !== "1"', 'checkoutBridge.redacted !== "1"',
                  'checkoutBridge.audit !== "4"']:
            self.assertIn(s, SMOKE + PLUGIN)

    def test_wp_layer_proof_and_apply_execute_under_stubs(self):
        # Regression for the post-merge deploy defect: the
        # WP layer (migrate, proof, apply) is executed for
        # real under stubs, including a WooCommerce stub
        # that throws when wc_get_product is called before
        # woocommerce_init, as happens on plugins_loaded.
        # The pre-fix layer died on that call and the proof
        # never recorded success; the fixed layer reads the
        # stored price before init and completes.
        harness = ROOT / "tests/run-story166-wp-layer.php"
        self.assertTrue(harness.exists())
        r = subprocess.run([PHP, str(harness)], capture_output=True, text=True, cwd=ROOT)
        self.assertEqual(r.returncode, 0, (r.stdout + r.stderr)[-3000:])
        self.assertIn("story166 wp-layer PASS", r.stdout)
        self.assertNotIn("Fatal error", r.stderr)

    def test_proof_is_guarded_and_snapshot_waits_for_woocommerce_init(self):
        proof = PLUGIN.split("function chilly_checkout_bridge_proof(")[1].split(
            "function chilly_checkout_bridge_proof_run")[0]
        self.assertIn("catch ( \\Throwable $error )", proof)
        self.assertIn("chilly_checkout_bridge_proof_run()", proof)
        self.assertIn("'chilly_checkout_bridge_proof_v1'", proof)
        snapshot = PLUGIN.split("function chilly_checkout_bridge_product_snapshot(")[1].split(
            "function chilly_checkout_bridge_booking(")[0]
        self.assertIn("did_action( 'woocommerce_init' )", snapshot)

    def test_story_contract(self):
        for s in ["Story 166", "Issue 259", "dry-run", "test2 only", "live",
                  "Ask Check Decide Save Pick", "Story ask:",
                  "- ASK:", "- CHECK:", "- DECIDE:", "- SAVE:", "- PICK:",
                  "policy/gates.json", "MAX_QUANTITY is 10",
                  "Exactly one Story 157 booking hold",
                  "Fixture proof is not live"]:
            self.assertIn(s, STORY)


if __name__ == "__main__":
    unittest.main()
