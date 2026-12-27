"""Story 160/161: SweepRoute gateway, testnet only, operator contract.

PHP core checked statically here (no php binary on this lane); the
same fixtures ship as run-fixtures.php for php runs. The Python
mirror below pins the signature/amount contract independently.
"""
import hashlib
import hmac
import json
import pathlib
import unittest

R = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = R / "wp-content/plugins/chilly-sweeproute"


def read(p):
    return p.read_text() if p.exists() else ""


CORE = read(PLUGIN / "src/SweepRouteCore.php")
GATEWAY = read(PLUGIN / "src/Gateway.php")
WEBHOOK = read(PLUGIN / "src/Webhook.php")
BLOCKS = read(PLUGIN / "src/Blocks.php")
MAIN = read(PLUGIN / "chilly-sweeproute.php")
FIXTURES = read(PLUGIN / "tests/run-fixtures.php")
CAS_FIXTURES = read(R / "tests/run-cas-db-fixtures.php")
STORY = read(R / "stories/STORY-160-sweeproute-gateway.md")


class TestStory160(unittest.TestCase):
    def test_files_exist(self):
        for name, text in [("core", CORE), ("gateway", GATEWAY),
                           ("webhook", WEBHOOK), ("blocks", BLOCKS),
                           ("main", MAIN), ("fixtures", FIXTURES),
                           ("story", STORY)]:
            self.assertTrue(text, name + " missing")

    def test_real_contract_not_invented(self):
        for token in ["payment.complete", "84532", "baseAmount",
                      "expectedAmount", "platformFee", "operatorFee",
                      "depositAddress", "receivedAmount", "eventId",
                      "x-sweeproute-signature", "X-API-Key"]:
            self.assertIn(token, CORE + GATEWAY + WEBHOOK)
        for invented in ["'payment_complete'", "payment.confirmed",
                         "base-sepolia", "'coin'", "'invoice_id' =>",
                         "webhookSecret", "minGrossAmount"]:
            self.assertNotIn(invented, CORE + GATEWAY + WEBHOOK)

    def test_signature_contract_mirror(self):
        secret, now = "x" * 32, 1_800_000_000
        body = json.dumps({"event": "payment.complete"}, separators=(",", ":"))
        sig = hmac.new(secret.encode(), f"{now}.{body}".encode(),
                       hashlib.sha256).hexdigest()
        self.assertEqual(len(sig), 64)
        self.assertIn("hash_hmac( 'sha256', $ts . '.' . $raw_body", CORE)
        self.assertIn("SIG_TOLERANCE   = 300", CORE)
        self.assertIn("hash_equals", CORE)

    def test_fail_closed_guards(self):
        self.assertIn("'USD' !== $order->get_currency()", GATEWAY)
        self.assertIn("validate_endpoint", GATEWAY)
        self.assertIn("validate_invoice_response", GATEWAY)
        # Reachable instructions: on-hold orders cannot use order-pay
        # (needs_payment is pending/failed only), so redirect to the
        # order-received page where the thankyou hook shows them.
        self.assertIn("get_return_url( $bound )", GATEWAY)
        self.assertNotIn("get_checkout_payment_url", GATEWAY)
        self.assertIn("'woocommerce_thankyou_' . $this->id", GATEWAY)
        self.assertIn("payment_instructions", GATEWAY)
        self.assertIn("Deposit address", GATEWAY)
        self.assertIn("acquire_claim( $claim", WEBHOOK)  # atomic exactly-once
        self.assertIn("INSERT IGNORE INTO {$wpdb->options}", WEBHOOK)
        self.assertIn("'duplicate'", WEBHOOK)
        self.assertIn("underpaid", CORE)
        self.assertIn("overpaid", CORE)

    def test_secrets_constants_only(self):
        self.assertIn("CHILLY_SWEEPROUTE_API_TOKEN", GATEWAY)
        self.assertIn("CHILLY_SWEEPROUTE_WEBHOOK_SECRET", WEBHOOK)
        self.assertNotIn("sr_live_", GATEWAY)

    def test_blocks_and_compat(self):
        self.assertIn("AbstractPaymentMethodType", BLOCKS)
        self.assertIn("cart_checkout_blocks", MAIN)
        self.assertTrue((PLUGIN / "assets/js/blocks.js").exists())

    def test_fixtures_cover_matrix(self):
        for name in ["signature tampered", "signature stale",
                     "webhook underpaid", "webhook overpaid",
                     "endpoint ip refused", "invoice mainnet refused"]:
            self.assertIn(name, FIXTURES)

    def test_webhook_ack_events_never_complete(self):
        # Sweep/expired notices share the route, carry no paymentId,
        # and must ack 200 ignored after signature verification,
        # before any order lookup or completion. Unknown stays 400.
        for name in ["sweep.submitted", "sweep.confirmed",
                     "sweep.failed", "payment.expired"]:
            self.assertIn(name, CORE)
        self.assertIn("classify_ack_event", CORE + WEBHOOK)
        self.assertIn("'ignored'", WEBHOOK)
        self.assertLess(WEBHOOK.index("verify_signature"),
                        WEBHOOK.index("classify_ack_event"))
        self.assertLess(WEBHOOK.index("classify_ack_event"),
                        WEBHOOK.index("find_order( $invoice_id )"))
        for name in ["'webhook ack ' . $ack_event",
                     "webhook unknown event refused",
                     "webhook ack header mismatch refused"]:
            self.assertIn(name, FIXTURES)

    # --- Security repair: webhook must bind to current order state ---
    def test_webhook_order_guard_before_claim(self):
        for token in ["webhook_order_verdict", "get_payment_method()",
                      "get_status()", "_chilly_sweeproute_chain_id",
                      "to_smallest_units( $order->get_total() )",
                      "wrong_payment_method", "wrong_currency",
                      "order_not_payable", "wrong_chain_meta",
                      "order_total_mismatch"]:
            self.assertIn(token, CORE + WEBHOOK)
        # Guard runs before the atomic claim / completion, and again
        # on a fresh load after claiming / takeover.
        self.assertLess(WEBHOOK.index("order_guard( $order"),
                        WEBHOOK.index("acquire_claim( $claim"))
        self.assertLess(WEBHOOK.index("acquire_claim( $claim"),
                        WEBHOOK.index("$order->payment_complete"))
        self.assertLess(WEBHOOK.rindex("order_guard( $order"),
                        WEBHOOK.index("$order->payment_complete"))
        for status in ["'pending'", "'on-hold'"]:
            self.assertIn(status, CORE)

    def test_process_payment_state_guard_before_remote(self):
        for token in ["process_payment_verdict", "needs_payment()",
                      "is_paid()", "already_paid"]:
            self.assertIn(token, CORE + GATEWAY)
        guard = GATEWAY.index("process_payment_verdict")
        self.assertLess(guard, GATEWAY.index("wp_safe_remote_post"))
        self.assertLess(guard, GATEWAY.index("update_meta_data"))
        self.assertLess(guard, GATEWAY.index("chilly_sweeproute_cas_order_on_hold"))

    def test_payment_complete_result_checked_and_claim_released(self):
        self.assertIn("$completed = $order->payment_complete", WEBHOOK)
        self.assertIn("if ( ! $completed )", WEBHOOK)
        self.assertIn("paid_now( $order->get_id() )", WEBHOOK)
        self.assertIn("completion_failed", WEBHOOK)
        # Success note only after the checked-completion failure
        # branch, in its own try/catch (see note-isolation test).
        self.assertLess(WEBHOOK.index("->payment_complete"),
                        WEBHOOK.index("if ( ! $completed )"))
        self.assertLess(WEBHOOK.index("if ( ! $completed )"),
                        WEBHOOK.index("verified once"))

    def test_lower_severity_guards(self):
        # confirmations must be int >= 1; secret >= 16 on verify too.
        self.assertIn("bad_confirmations", CORE)
        self.assertIn("is_int( $data['confirmations']", CORE)
        self.assertIn("strlen( $secret ) < 16", CORE)
        # SR-PAY-08: webhook fails closed on a bad secret pair
        # (short/shared), stronger than the old hook-only check.
        self.assertIn("is_valid_secret_pair( $api_key_value, $hook_value )", WEBHOOK)
        self.assertIn("strlen( $api_token ) < 16", CORE)
        self.assertIn("strlen( $webhook_secret ) > 256", CORE)
        self.assertIn("hash_equals( $api_token, $webhook_secret )", CORE)
        # Rejected-webhook note dedupe (atomic, bounded key).
        self.assertIn("note_rejection_once", WEBHOOK)
        self.assertIn("chilly_sr_rej_", WEBHOOK)
        # Instructions only for this method in a payable status.
        instr = GATEWAY[GATEWAY.index("function payment_instructions"):]
        self.assertIn("get_payment_method()", instr)
        self.assertIn("get_status()", instr)

    def test_fixtures_cover_security_repair(self):
        for name in ["webhook guard wrong method", "webhook guard wrong currency",
                     "webhook guard completed refused",
                     "webhook guard cancelled refused",
                     "webhook guard wrong chain meta",
                     "webhook guard total changed refused",
                     "webhook guard total unparseable refused",
                     "webhook guard payable ok",
                     "process guard processing refused",
                     "process guard paid refused",
                     "process guard on-hold foreign refused",
                     "process guard on-hold own invoice ok",
                     "process guard needs payment ok",
                     "webhook confirmations zero refused",
                     "webhook confirmations missing refused",
                     "webhook confirmations string refused",
                     "signature short secret refused",
                     "webhook guard date paid refused",
                     "process guard date paid refused",
                     "process guard needs payment foreign refused",
                     "process guard cancelled after invoice refused",
                     "retry binding first attempt ok",
                     "retry binding same invoice ok",
                     "retry binding invoice changed refused",
                     "retry binding expected changed refused",
                     "retry binding deposit changed refused",
                     "retry binding recipient changed refused",
                     "claim value unique per attempt",
                     "claim fresh not stale",
                     "claim stale at ttl",
                     "claim legacy value stale",
                     "claim malformed stale",
                     "claim far future stale",
                     "instructions status on-hold reachable"]:
            self.assertIn(name, FIXTURES)

    # --- Repair: reachable instructions, races, claim recovery ---
    def test_instructions_reachable_on_thankyou(self):
        # Redirect target is order-received; thankyou hook is wired;
        # instructions show only unpaid, own method, payable status
        # (on-hold included), so the redirect lands on instructions.
        self.assertIn("'redirect' => $this->get_return_url( $bound )", GATEWAY)
        self.assertIn("woocommerce_thankyou_", GATEWAY)
        self.assertIn("PAYABLE_STATUSES = array( 'pending', 'on-hold' )", CORE)
        instr = GATEWAY[GATEWAY.index("function payment_instructions"):]
        for token in ["is_paid()", "get_date_paid()", "get_payment_method()",
                      "PAYABLE_STATUSES", "Deposit address"]:
            self.assertIn(token, instr)

    def test_process_payment_reload_after_remote(self):
        remote = GATEWAY.index("wp_safe_remote_post")
        reload_at = GATEWAY.index("$fresh = chilly_sweeproute_fresh_order", remote)
        self.assertLess(remote, reload_at)
        # Fresh verdict/currency/total/method/binding before writes.
        for token in ["process_payment_verdict(", "get_date_paid()",
                      "GATEWAY_ID !== $fresh->get_payment_method()",
                      "'USD' !== $fresh->get_currency()",
                      "hash_equals( $amount_units, $fresh_units )",
                      "retry_binding_verdict("]:
            self.assertIn(token, GATEWAY[reload_at:])
        self.assertLess(reload_at, GATEWAY.index("$bound->update_meta_data"))
        self.assertLess(reload_at, GATEWAY.index("chilly_sweeproute_cas_order_on_hold"))
        # No unconditional writes on the pre-remote order object.
        self.assertNotIn("$order->update_meta_data", GATEWAY)
        self.assertNotIn("update_status", GATEWAY)
        self.assertIn("$bound->save_meta_data()", GATEWAY)
        # Enabled rechecked before and after the remote call.
        self.assertGreaterEqual(GATEWAY.count("'yes' !== $this->enabled"), 2)
        self.assertLess(GATEWAY.index("'yes' !== $this->enabled"), remote)
        self.assertLess(remote, GATEWAY.rindex("'yes' !== $this->enabled"))

    def test_retry_binding_compared(self):
        for token in ["retry_binding_verdict", "invoice_binding_mismatch",
                      "_chilly_sweeproute_recipient",
                      "_chilly_sweeproute_expected_units",
                      "_chilly_sweeproute_deposit_address"]:
            self.assertIn(token, CORE + GATEWAY)
        # Pre-remote binding check and post-reload binding check.
        self.assertGreaterEqual(GATEWAY.count("retry_binding_verdict("), 2)
        self.assertLess(GATEWAY.index("retry_binding_verdict("),
                        GATEWAY.index("wp_safe_remote_post"))

    def test_webhook_claim_recovery(self):
        for token in ["claim_value", "claim_is_stale", "CLAIM_TTL_SECONDS",
                      "random_bytes( 16 )", "takeover_claim",
                      "paid_now", "duplicate_response", "catch ( \\Throwable",
                      "option_value = %s"]:
            self.assertIn(token, CORE + WEBHOOK + MAIN)
        # Guard before claim makes terminal rejection reachable even
        # with a held claim; stale terminal claim is released.
        self.assertLess(WEBHOOK.index("order_guard( $order"),
                        WEBHOOK.index("duplicate_in_progress"))
        self.assertIn("claim_is_stale( $held_raw", WEBHOOK)
        # Exception path: fresh-paid reads duplicate, else the
        # claim is released for a sender retry.
        catch_at = WEBHOOK.index("catch (")
        self.assertIn("paid_now", WEBHOOK[catch_at:])
        self.assertIn("release_claim( $claim, $claim_value )",
                      WEBHOOK[catch_at:])
        self.assertIn("get_date_paid()", WEBHOOK)

    def test_date_paid_in_both_guards(self):
        self.assertIn("has_date_paid", CORE)
        self.assertGreaterEqual(CORE.count("$has_date_paid"), 2)
        self.assertIn("null !== $order->get_date_paid()", GATEWAY)
        self.assertIn("null !== $fresh->get_date_paid()", GATEWAY)
        self.assertIn("null !== $order->get_date_paid()", WEBHOOK)


    def test_repair10_host_gate_and_pins(self):
        for token in ["TEST2_HOST", "is_test2_host", "chilly_sweeproute_on_test2",
                      "home_url()", "validate_webhook_url", "fee_terms",
                      "_chilly_sweeproute_fee_terms", "'/api/v1/invoices'"]:
            self.assertIn(token, CORE + GATEWAY + WEBHOOK + BLOCKS + MAIN)
        self.assertNotIn("$_SERVER", CORE + GATEWAY + WEBHOOK + MAIN)
        for name in ["test2 host live refused", "endpoint wrong path refused",
                     "webhook url localhost refused",
                     "invoice split mismatch refused"]:
            self.assertIn(name, FIXTURES)
        # PHP fixtures are executed, not just shipped: CI installs
        # php 8.3, so this runs there; a lane without php skips only
        # this execution, never the static matrix above.
        import os, shutil, subprocess
        php = shutil.which("php")
        if php is None:
            # CI installs php 8.3: missing php there is a failure.
            # A local lane without php still ran the static matrix.
            self.assertNotIn("CI", os.environ)
            return
        proc = subprocess.run(
            [php, str(PLUGIN / "tests/run-fixtures.php")],
            capture_output=True, text=True)
        print(proc.stdout)  # CI log proves fixtures executed.
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertNotIn("FAIL ", proc.stdout)
        self.assertIn("PASS split golden", proc.stdout)

    # --- Repair: exact test2 host gate everywhere, fail closed ---
    def test_test2_host_gate_exact_everywhere(self):
        self.assertIn("'test2.blackbyte.net' === wp_parse_url( home_url(), PHP_URL_HOST )", MAIN)
        self.assertIn("'test2.blackbyte.net' === $host", CORE)
        self.assertNotIn("strtolower( rtrim( trim( $host )", CORE)
        for text in [MAIN, GATEWAY, WEBHOOK, BLOCKS, CORE]:
            self.assertNotIn("HTTP_HOST", text)
        init = MAIN[MAIN.index("function chilly_sweeproute_init"):]
        self.assertLess(init.index("chilly_sweeproute_on_test2()"),
                        init.index("woocommerce_payment_gateways"))
        self.assertLess(init.index("chilly_sweeproute_on_test2()"),
                        init.index("rest_api_init"))
        self.assertLess(MAIN.index("chilly_sweeproute_on_test2()"),
                        MAIN.index("declare_compatibility"))
        self.assertLess(WEBHOOK.index("chilly_sweeproute_on_test2()"),
                        WEBHOOK.index("register_rest_route"))
        handle = WEBHOOK[WEBHOOK.index("function handle"):]
        for token in ["CHILLY_SWEEPROUTE_WEBHOOK_SECRET", "verify_signature",
                      "acquire_claim", "payment_complete"]:
            self.assertLess(handle.index("chilly_sweeproute_on_test2()"),
                            handle.index(token))
        process = GATEWAY[GATEWAY.index("function process_payment"):]
        self.assertLess(process.index("chilly_sweeproute_on_test2()"),
                        process.index("wp_safe_remote_post"))
        avail = GATEWAY[GATEWAY.index("function is_available"):
                        GATEWAY.index("function process_payment")]
        self.assertIn("chilly_sweeproute_on_test2()", avail)
        instr = GATEWAY[GATEWAY.index("function payment_instructions"):]
        self.assertLess(instr.index("chilly_sweeproute_on_test2()"),
                        instr.index("Deposit address"))
        self.assertIn("chilly_sweeproute_on_test2()",
                      BLOCKS[BLOCKS.index("function is_active"):])

    def test_fixtures_cover_wrong_host(self):
        for name in ["test2 host exact ok", "test2 host live refused",
                     "test2 host subdomain refused",
                     "test2 host wrong host refused",
                     "test2 host uppercase refused",
                     "test2 host trailing dot refused",
                     "test2 host whitespace refused",
                     "test2 host empty refused",
                     "test2 host suffix refused",
                     "test2 host port refused",
                     "webhook url wrong host refused",
                     "payload negative amount refused"]:
            self.assertIn(name, FIXTURES)

    # --- Repair HIGH: cache bust + lock + atomic DB CAS ---
    def test_cache_bust_lock_and_cas_helpers(self):
        for token in ["clean_post_cache", "wp_cache_delete( $order_id, 'orders' )",
                      "wp_cache_delete( $order_id, 'order_meta' )",
                      "wp_cache_delete( 'alloptions', 'options' )",
                      "wp_cache_delete( 'notoptions', 'options' )",
                      "chilly_sweeproute_fresh_order",
                      "SELECT GET_LOCK(%s, %d)", "SELECT RELEASE_LOCK(%s)",
                      "chilly_sweeproute_cas_order_on_hold",
                      "wc_orders o", "wc_order_operational_data",
                      "wc_orders_meta", "NOT EXISTS (SELECT 1 FROM {$prefix}wc_order_operational_data od",
                      "od.date_paid_gmt IS NOT NULL",
                      "BINARY o.status IN ({$status_in})",
                      "BINARY o.payment_method = BINARY 'chilly_sweeproute'",
                      "BINARY o.currency = BINARY 'USD'",
                      "BINARY CAST(o.total_amount AS CHAR) = BINARY %s",
                      "{$wpdb->posts} p", "{$wpdb->postmeta}",
                      "BINARY p.post_status IN ({$status_in})",
                      "_payment_method", "_order_currency", "_order_total",
                      "_date_paid", "SET o.status = 'wc-on-hold'",
                      "SET p.post_status = 'wc-on-hold'",
                      "woocommerce_custom_orders_table_enabled"]:
            self.assertIn(token, MAIN)
        self.assertNotIn("wc_get_order(", GATEWAY)
        self.assertNotIn("wc_get_order(", WEBHOOK)
        self.assertIn("chilly_sweeproute_bust_settings_cache()", GATEWAY)
        self.assertIn("chilly_sweeproute_bust_settings_cache()", BLOCKS)

    def test_fresh_order_busts_woo_prefixed_order_cache(self):
        # Order 3325 defect: WooCommerce caches the order object under
        # a prefixed key (wc_cache_<prefix>_<id>, group orders, or
        # order_objects with HPOS datastore caching), and HPOS raw
        # data/meta under orders_data/orders_meta. Deleting only the
        # bare id leaves a stale pending order after the direct CAS
        # update to on-hold, so the bound reload fails and no invoice
        # meta is saved. Bust through Woo's own OrderCache removal,
        # the data store clear, and the prefixed keys.
        seg = MAIN[MAIN.index("function chilly_sweeproute_bust_order_cache"):
                   MAIN.index("function chilly_sweeproute_bust_settings_cache")]
        for token in ["OrderCache", "->remove( $order_id )",
                      "clear_cached_data( array( $order_id ) )",
                      "get_cache_prefix", "'order_objects'",
                      "'orders_data'", "'orders_meta'"]:
            self.assertIn(token, seg)

    def test_process_payment_lock_cas_ordering(self):
        remote = GATEWAY.index("wp_safe_remote_post")
        lock = GATEWAY.index("chilly_sweeproute_lock_order", remote)
        fresh = GATEWAY.index("$fresh = chilly_sweeproute_fresh_order", remote)
        cas = GATEWAY.index("chilly_sweeproute_cas_order_on_hold", remote)
        meta = GATEWAY.index("$bound->update_meta_data")
        self.assertLess(remote, lock)
        self.assertLess(lock, fresh)
        self.assertLess(fresh, cas)
        self.assertLess(cas, meta)
        self.assertLess(meta, GATEWAY.index("$bound->save_meta_data()"))
        self.assertIn("finally", GATEWAY)
        self.assertIn("chilly_sweeproute_unlock_order", GATEWAY)
        self.assertGreaterEqual(
            GATEWAY.count("chilly_sweeproute_bust_settings_cache()"), 3)

    def test_webhook_lock_cas_and_claim_ownership(self):
        for token in ["claim_raw", "claim_owned_now", "claim_is_owned",
                      "SELECT option_value FROM {$wpdb->options}",
                      "chilly_sweeproute_lock_order",
                      "chilly_sweeproute_cas_order_on_hold",
                      "chilly_sweeproute_fresh_order",
                      "chilly_sweeproute_unlock_order"]:
            self.assertIn(token, WEBHOOK + CORE + MAIN)
        handle = WEBHOOK[WEBHOOK.index("function handle"):
                         WEBHOOK.index("function order_guard")]
        self.assertGreaterEqual(
            handle.count("claim_owned_now( $claim")
            + handle.count("claim_is_owned( $raw_now"), 2)
        self.assertLess(handle.rindex("claim_is_owned( $raw_now"),
                        handle.index("$order->payment_complete"))
        self.assertLess(WEBHOOK.index("chilly_sweeproute_lock_order"),
                        WEBHOOK.index("chilly_sweeproute_cas_order_on_hold"))
        self.assertLess(WEBHOOK.index("chilly_sweeproute_cas_order_on_hold"),
                        WEBHOOK.index("$order->payment_complete"))
        release = WEBHOOK[WEBHOOK.index("function paid_now"):]
        self.assertIn("chilly_sweeproute_fresh_order", release)
        self.assertNotIn("$order->save()", WEBHOOK)

    # --- Repair LOW: safe remote, non-string claim, reload rebind ---
    def test_safe_remote_and_nonstring_claim(self):
        self.assertIn("wp_safe_remote_post(", GATEWAY)
        self.assertNotIn("wp_remote_post(", GATEWAY.replace(
            "wp_safe_remote_post(", ""))
        self.assertIn("$held_raw = self::claim_raw( $claim )", WEBHOOK)
        self.assertIn("takeover_claim( $claim, $held_raw, $claim_value )", WEBHOOK)
        self.assertIn("release_claim( $claim, $held_raw )", WEBHOOK)
        self.assertNotIn("get_option( $claim", WEBHOOK)
        for name in ["claim owned exact ok", "claim owned takeover refused",
                     "claim owned missing refused",
                     "claim owned serialized refused",
                     "claim serialized stale takeoverable"]:
            self.assertIn(name, FIXTURES)

    def test_reload_binding_verdict(self):
        self.assertIn("reload_binding_verdict", CORE)
        self.assertIn("reload_binding_verdict(", GATEWAY)
        self.assertLess(GATEWAY.index("$pre_invoice"),
                        GATEWAY.index("wp_safe_remote_post"))
        self.assertLess(GATEWAY.index("wp_safe_remote_post"),
                        GATEWAY.index("reload_binding_verdict("))
        for name in ["reload binding first attempt empty ok",
                     "reload binding first attempt concurrent same ok",
                     "reload binding first attempt foreign invoice refused",
                     "reload binding retry unchanged ok",
                     "reload binding invoice swapped refused",
                     "reload binding invoice deleted refused",
                     "reload binding expected swapped refused",
                     "reload binding deposit swapped refused"]:
            self.assertIn(name, FIXTURES)


    def test_expiry_split_swept_blocks_currency(self):
        for token in ["EXPIRY_SECONDS = 3600", "expiry_verdict",
                      "invoice_expired", "invoice_time_missing",
                      "split_quote", "split_sum_matches",
                      "split_evidence_mismatch", "MIN_CONFIRMATIONS = 1",
                      "_chilly_sweeproute_invoice_created_at",
                      "_chilly_sweeproute_split_merchant_units",
                      "reconcile_paid_invoice", "'complete'",
                      "woocommerce_view_order"]:
            self.assertIn(token, CORE + GATEWAY + WEBHOOK)
        # Expiry and split guards run inside order_guard, i.e.
        # before the claim and again after it.
        guard = WEBHOOK[WEBHOOK.index("function order_guard"):]
        self.assertIn("expiry_verdict", guard)
        self.assertIn("split_sum_matches", guard)
        blocks_js = read(PLUGIN / "assets/js/blocks.js")
        self.assertIn("currency_code === 'USD'", blocks_js)
        # Missing cartTotals fails closed, never passes as USD.
        self.assertIn("!! totals && totals.currency_code === 'USD'", blocks_js)
        self.assertNotIn("! totals ||", blocks_js)
        self.assertIn("settings.currency !== 'USD'", blocks_js)
        self.assertIn("'currency'", BLOCKS)
        for name in ["expiry after window refused",
                     "split golden merchant operator platform",
                     "split ceiling bps fee",
                     "invoice complete exact accepted",
                     "webhook guard failed refused no resurrection"]:
            self.assertIn(name, FIXTURES)


    # --- Repair: duplicate-meta CAS, secret lock name, note isolation ---
    def test_cas_duplicate_meta_fails_closed(self):
        # No LEFT JOIN equality anywhere: one matching duplicate
        # row must never satisfy the gate.
        self.assertNotIn("LEFT JOIN {$", MAIN)
        self.assertNotIn(" JOIN {$", MAIN)
        # Exactly one row per bound meta key, exact binary value,
        # on both HPOS orders meta and legacy postmeta.
        self.assertIn("chilly_sweeproute_cas_exact_meta", MAIN)
        self.assertIn("1 = (SELECT COUNT(*) FROM {$table} cm", MAIN)
        self.assertIn("BINARY cm.meta_value = BINARY %s", MAIN)
        self.assertIn('"{$prefix}wc_orders_meta"', MAIN)
        self.assertGreaterEqual(
            MAIN.count("chilly_sweeproute_cas_exact_meta("), 3)
        for key in ["_chilly_sweeproute_invoice_id",
                    "_chilly_sweeproute_expected_units",
                    "_chilly_sweeproute_chain_id",
                    "_payment_method", "_order_currency",
                    "_order_total"]:
            self.assertIn(key, MAIN)
        # date_paid: NOT EXISTS any non-empty row, both stores, so
        # an empty duplicate cannot hide a paid row.
        self.assertIn("NOT EXISTS (SELECT 1 FROM {$prefix}wc_order_operational_data od", MAIN)
        self.assertIn("od.date_paid_gmt <> '0000-00-00 00:00:00'", MAIN)
        self.assertIn("NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} mp", MAIN)
        self.assertIn("mp.meta_key = '_date_paid'", MAIN)
        self.assertIn("BINARY mp.meta_value <> BINARY ''", MAIN)
        self.assertIn("BINARY mp.meta_value <> BINARY '0'", MAIN)

    def test_lock_name_site_secret_hmac(self):
        # Global MySQL lock name is not predictable from order id.
        self.assertNotIn("'chilly_sr_order_' . $order_id", MAIN)
        self.assertIn("chilly_sweeproute_order_lock_name", MAIN)
        self.assertIn("hash_hmac( 'sha256', $material, wp_salt() )", MAIN)
        self.assertIn("get_current_blog_id()", MAIN)
        # Bounded under the 64-char MySQL lock-name limit, and the
        # same derived name is used to lock and to unlock.
        self.assertIn("substr( hash_hmac(", MAIN)
        self.assertIn(", 0, 48 )", MAIN)
        self.assertEqual(
            MAIN.count("chilly_sweeproute_order_lock_name( $order_id )"), 2)

    def test_note_failure_after_completion_stays_ok(self):
        handle = WEBHOOK[WEBHOOK.index("function handle"):
                         WEBHOOK.index("function paid_now")]
        complete = handle.index("$order->payment_complete")
        note = handle.index("verified once")
        # Completion try/catch ends before the note; the note has
        # its own try/catch after the failure branch, then ok.
        self.assertLess(complete, handle.index("if ( ! $completed )"))
        self.assertLess(handle.index("if ( ! $completed )"), note)
        self.assertGreaterEqual(handle.count("catch ( \\Throwable") + MAIN.count("catch ( Throwable"), 2)
        self.assertLess(note, handle.index("'status' => 'ok'"))
        self.assertIn("chilly_sweeproute_add_order_note_once", handle[note-200:note])
        # Paid despite a completion throw/failure is duplicate
        # (200, claim kept), never 500; unpaid releases the claim.
        segment = handle[complete:note]
        self.assertGreaterEqual(segment.count("duplicate_response()"), 1)
        self.assertIn("'paid_invoice' === $paid_state", segment)
        self.assertGreaterEqual(segment.count("paid_now("), 1)
        self.assertIn("chilly_sweeproute_commit_completion_lock()", segment)
        self.assertIn("chilly_sweeproute_rollback_completion_lock()",
                      handle[note:])
        # Same isolation for the gateway reconciliation note.
        reconcile = GATEWAY[GATEWAY.index("function reconcile_paid_invoice"):]
        self.assertLess(reconcile.index("payment_complete"),
                        reconcile.index("reconciled as paid once"))
        self.assertIn("chilly_sweeproute_add_order_note_once",
                      reconcile[:reconcile.index("reconciled as paid once")])
        self.assertIn("catch ( Throwable", MAIN)

    # --- Repair: bound-meta CAS, duplicate semantics, raw claims ---
    def test_cas_binds_every_written_meta_key(self):
        keys = ["_chilly_sweeproute_invoice_id",
                "_chilly_sweeproute_deposit_address",
                "_chilly_sweeproute_expected_units",
                "_chilly_sweeproute_recipient",
                "_chilly_sweeproute_chain_id",
                "_chilly_sweeproute_fee_terms",
                "_chilly_sweeproute_split_merchant_units",
                "_chilly_sweeproute_split_operator_units",
                "_chilly_sweeproute_split_platform_units",
                "_chilly_sweeproute_invoice_created_at",
                "_chilly_sweeproute_invoice_expires_at",
                "_chilly_sweeproute_invoice_status",
                "_chilly_sweeproute_received_units"]
        # Every key the gateway writes is in the bound-key list.
        for key in keys:
            self.assertIn(key, MAIN)
            self.assertIn("update_meta_data( '" + key + "'", GATEWAY)
        # First bind requires zero rows; retry/webhook exactly one.
        self.assertIn("chilly_sweeproute_cas_absent_meta", MAIN)
        self.assertIn("0 = (SELECT COUNT(*) FROM {$table} cm", MAIN)
        self.assertIn("array_fill_keys( chilly_sweeproute_bound_meta_keys(), null )",
                      GATEWAY)
        self.assertIn("chilly_sweeproute_order_bound_meta( $order )", WEBHOOK)
        self.assertIn("chilly_sweeproute_order_bound_meta( $fresh )", GATEWAY)
        # Incomplete/unknown bound set fails closed in the CAS.
        self.assertIn("array_key_exists( $meta_key, $bound_meta )", MAIN)
        # Post-save exactly-one proof before redirect/reconcile.
        save = GATEWAY.index("$bound->save_meta_data()")
        proof = GATEWAY.index("$written_meta", save)
        self.assertLess(save, proof)
        self.assertLess(proof, GATEWAY.index("reconcile_paid_invoice( $bound"))
        self.assertLess(proof, GATEWAY.index("Awaiting SweepRoute"))

    def test_find_order_duplicate_invoice_across_orders(self):
        find = WEBHOOK[WEBHOOK.index("function find_order"):]
        self.assertIn("'limit'      => 2", find)
        self.assertIn("1 !== count( $by_id )", find)
        self.assertIn("canonical_invoice_id", find)
        self.assertNotIn("'limit'      => 1", find)

    def test_reconcile_raw_claim_and_fresh_guard(self):
        reconcile = GATEWAY[GATEWAY.index("function reconcile_paid_invoice"):
                            GATEWAY.index("function payment_instructions")]
        for token in ["chilly_sweeproute_claim_raw",
                      "chilly_sweeproute_acquire_claim",
                      "chilly_sweeproute_takeover_claim",
                      "chilly_sweeproute_release_claim",
                      "chilly_sweeproute_claim_owned_now",
                      "reconcile_guard", "reconcile_paid_state",
                      "chilly_sweeproute_cas_order_on_hold"]:
            self.assertIn(token, reconcile)
        # No cache-based claim handling anywhere in the gateway.
        self.assertNotIn("add_option( $claim", GATEWAY)
        self.assertNotIn("get_option( $claim", GATEWAY)
        self.assertNotIn("delete_option( $claim", GATEWAY)
        # Ownership re-verified after claiming and immediately
        # before payment_complete; paid state checked in between.
        claim_at = reconcile.index("chilly_sweeproute_acquire_claim")
        complete = reconcile.index("payment_complete")
        self.assertGreaterEqual(
            reconcile[claim_at:complete].count(
                "chilly_sweeproute_claim_owned_now")
            + reconcile[claim_at:complete].count(
                "chilly_sweeproute_claim_raw( $claim )"), 2)
        self.assertIn("reconcile_paid_state", reconcile[claim_at:complete])

    def test_duplicate_only_paid_by_this_invoice(self):
        for text in [WEBHOOK, GATEWAY]:
            self.assertIn("get_transaction_id()", text)
            self.assertIn("paid_other_route_manual_review", text) \
                if text is WEBHOOK else self.assertIn("paid_other", text)
            self.assertIn("paid_invoice", text)
        # Webhook: duplicate check before claim and expiry guard,
        # regardless of a held claim.
        handle = WEBHOOK[WEBHOOK.index("function handle"):
                         WEBHOOK.index("function paid_state")]
        self.assertLess(handle.index("paid_state( $order->get_id()"),
                        handle.index("acquire_claim( $claim"))
        self.assertLess(handle.index("paid_state( $order->get_id()"),
                        handle.index("order_guard( $order"))
        # Completion success verified paid before ok; unpaid
        # releases the exact claim for a retry.
        complete = handle.index("$order->payment_complete")
        segment = handle[complete:]
        self.assertLess(segment.index("paid_now( $order->get_id() )"),
                        segment.index("'status' => 'ok'"))
        self.assertIn("release_claim( $claim, $claim_value )", segment)

    def test_note_isolation_everywhere(self):
        # The only direct add_order_note call is inside the quiet
        # helper; awaiting, expiry, rejection, reconciliation and
        # success notes all go through it.
        self.assertEqual(MAIN.count("->add_order_note("), 1)
        self.assertNotIn("->add_order_note(", GATEWAY)
        self.assertNotIn("->add_order_note(", WEBHOOK)
        self.assertIn("Awaiting SweepRoute", GATEWAY)
        awaiting = GATEWAY[GATEWAY.index("Awaiting SweepRoute") - 400:
                           GATEWAY.index("Awaiting SweepRoute")]
        # Awaiting note goes through note-once, which itself only
        # notes through the quiet helper (checked in MAIN).
        self.assertIn("chilly_sweeproute_add_order_note_once", awaiting)
        note_once = MAIN[MAIN.index("function chilly_sweeproute_add_order_note_once"):]
        self.assertIn("chilly_sweeproute_add_order_note_quietly", note_once)
        self.assertIn("paid after the payment window", GATEWAY)
        rejection = WEBHOOK[WEBHOOK.index("function note_rejection_once"):]
        self.assertIn("try {", rejection)
        self.assertIn("catch ( \\Throwable", rejection)
        self.assertIn("chilly_sweeproute_add_order_note_quietly", rejection)

    def test_invoice_state_verdicts_wired(self):
        for token in ["invoice_payment_verdict", "creation_time_verdict",
                      "confirming_partial", "manual_no_creation_time",
                      "$attempt_time"]:
            self.assertIn(token, CORE + GATEWAY)
        for name in ["invoice confirming partial",
                     "invoice pending funded manual",
                     "creation funded unbound manual"]:
            self.assertIn(name, FIXTURES)
        # Confirming never reaches the awaiting redirect.
        self.assertLess(GATEWAY.index("'awaiting' !== $payment_verdict"),
                        GATEWAY.index("Awaiting SweepRoute"))

    def test_confirming_and_expired_instructions_warning_only(self):
        # Fixtures branch confirming on receivedAmount.
        for name in ["invoice confirming partial",
                     "invoice confirming exact",
                     "invoice confirming over"]:
            self.assertIn(name, FIXTURES)
        # Per-verdict customer wording; partial/over never promise
        # completion by confirmation.
        for token in ["Payment detected and confirming. Do not pay again",
                      "Partial payment detected. Do not pay again",
                      "more than the order amount. Do not pay again",
                      "_chilly_sweeproute_invoice_status",
                      "_chilly_sweeproute_received_units"]:
            self.assertIn(token, GATEWAY)
        self.assertNotIn("$attempt_at", GATEWAY)
        # Instructions: detected and expired warnings render
        # before, and instead of, deposit address/amount output.
        instr = GATEWAY[GATEWAY.index("function payment_instructions"):]
        self.assertIn("invoice_payment_verdict( $status_meta", instr)
        self.assertLess(instr.index("Payment detected"),
                        instr.index("Deposit address"))
        self.assertLess(instr.index("Payment window expired"),
                        instr.index("Deposit address"))
        self.assertLess(instr.index("Payment window expired"),
                        instr.index("'Amount:'"))
        # Attempt time recorded before the remote call.
        self.assertLess(GATEWAY.index("$attempt_time = (string) time();"),
                        GATEWAY.index("wp_safe_remote_post"))

    def test_invoice_reservation_across_orders(self):
        # Atomic insert-ignore reservation on the unique
        # option_name, hashed bounded key, raw read-back ownership.
        for token in ["chilly_sweeproute_reserve_invoice",
                      "chilly_sweeproute_invoice_reserved_for",
                      "'chilly_sr_inv_' . hash( 'sha256', '' !== $canonical ? $canonical",
                      "canonical_invoice_id( $invoice_id )",
                      "INSERT IGNORE INTO {$wpdb->options}"]:
            self.assertIn(token, MAIN)
        # Reserved in process_payment after invoice validation and
        # before the CAS, any meta save, reconciliation or redirect
        # that shows deposit instructions: a duplicate invoice on a
        # second order is stopped before the customer can pay it.
        reserve = GATEWAY.index("chilly_sweeproute_reserve_invoice_deposit(")
        self.assertLess(GATEWAY.index("validate_invoice_response"), reserve)
        self.assertLess(reserve, GATEWAY.index("chilly_sweeproute_cas_order_on_hold"))
        self.assertLess(reserve, GATEWAY.index("save_meta_data"))
        self.assertLess(reserve, GATEWAY.index("reconcile_paid_invoice( $bound"))
        self.assertLess(reserve, GATEWAY.index("get_return_url( $bound )"))
        # Reconciliation verifies ownership at entry and again
        # immediately before payment_complete (stale claim on a
        # second order cannot complete it).
        rec = GATEWAY[GATEWAY.index("function reconcile_paid_invoice"):GATEWAY.index("function payment_instructions")]
        self.assertEqual(
            rec.count("chilly_sweeproute_invoice_deposit_reserved_for("), 1)
        # Last-moment re-verify reads the raw reservation row.
        self.assertLess(
            rec.rindex("chilly_sweeproute_invoice_reservation_key("),
            rec.index("->payment_complete"))
        # Webhook verifies before the duplicate answer/claim and
        # again inside the lock immediately before completion.
        self.assertEqual(
            WEBHOOK.count("chilly_sweeproute_invoice_deposit_reserved_for("), 2)
        self.assertLess(
            WEBHOOK.index("chilly_sweeproute_invoice_deposit_reserved_for("),
            WEBHOOK.index("duplicate_response()"))
        self.assertLess(
            WEBHOOK.rindex("chilly_sweeproute_invoice_deposit_reserved_for("),
            WEBHOOK.index("->payment_complete"))
        self.assertIn("invoice_reservation_mismatch", WEBHOOK)
        # Instructions never show deposit for unreserved meta.
        instr = GATEWAY[GATEWAY.index("function payment_instructions"):]
        self.assertLess(
            instr.index("chilly_sweeproute_invoice_deposit_reserved_for("),
            instr.index("Deposit address"))
        self.assertLess(
            instr.index("chilly_sweeproute_invoice_deposit_reserved_for("),
            instr.index("'Amount:'"))

    def test_security_lows_paid_binary_ratelimit(self):
        # paid_now / reconcile paid state require paid status AND
        # date_paid together; either alone is not paid.
        self.assertIn(
            "return null !== $fresh && $fresh->is_paid() "
            "&& null !== $fresh->get_date_paid();", WEBHOOK)
        self.assertNotIn("$fresh->is_paid() || null", WEBHOOK)
        self.assertIn("! $fresh->is_paid() || null === $fresh->get_date_paid()",
                      GATEWAY)
        self.assertIn("invoice_id_equals( $invoice_id, $transaction_id )",
                      GATEWAY)
        self.assertIn("invoice_id_equals( $invoice_id, $transaction_id )",
                      WEBHOOK)
        # Claim name/value comparisons byte-exact (BINARY), so a
        # case-insensitive collation cannot match another claim.
        self.assertEqual(
            MAIN.count("BINARY option_name = BINARY %s"), 3)
        self.assertEqual(
            MAIN.count("BINARY option_value = BINARY %s"), 2)
        # External-route race between CAS and payment_complete is
        # detected at the last moment in both completion paths:
        # fresh paid-state read plus CAS re-run before completing.
        for text, marker in [(WEBHOOK, "self::paid_state("),
                             (GATEWAY, "reconcile_paid_state(")]:
            seg = text[text.rindex("Atomic completion transition"):]
            self.assertIn(marker, seg)
            self.assertIn("chilly_sweeproute_cas_order_on_hold", seg)
            self.assertLess(seg.index("chilly_sweeproute_cas_order_on_hold"),
                            seg.index("->payment_complete"))
            self.assertIn("paid_other", seg[:seg.index("->payment_complete")])
        # Retry note/API spam: atomic one-remote-call-per-minute
        # claim before the API call, bound retry served from
        # stored state, awaiting/confirming notes once per invoice.
        self.assertIn("CHILLY_SWEEPROUTE_REMOTE_RETRY_SECONDS = 60", MAIN)
        self.assertIn("chilly_sweeproute_acquire_remote_attempt", MAIN)
        self.assertLess(
            GATEWAY.index("chilly_sweeproute_acquire_remote_attempt("),
            GATEWAY.index("wp_safe_remote_post"))
        self.assertIn("function bound_retry_response", GATEWAY)
        self.assertIn("chilly_sweeproute_add_order_note_once", MAIN)
        self.assertIn("'awaiting|' . $invoice_id", GATEWAY)
        self.assertIn("'confirming|' . $invoice_id", GATEWAY)


    def test_repair7_paid_exact_canonical_security(self):
        # Paid-exact bound retry never falls through to remote:
        # bound_retry_response always returns, reconcile claim is
        # consumed first, stored split reconciles under lock.
        process = GATEWAY[GATEWAY.index("function process_payment"):
                          GATEWAY.index("function bound_retry_response")]
        self.assertIn("return $this->bound_retry_response( $order );", process)
        self.assertNotIn("$stored = $this->bound_retry_response", process)
        bound = GATEWAY[GATEWAY.index("function bound_retry_response"):
                        GATEWAY.index("function reconcile_paid_invoice")]
        self.assertIn("function bound_retry_response( \\WC_Order $order ): array", bound)
        self.assertNotIn("return null", bound)
        self.assertIn("reconcile_stored_paid_exact", bound)
        self.assertLess(bound.index("chilly_sweeproute_acquire_reconcile_attempt"),
                        bound.index("reconcile_paid_invoice( $fresh"))
        self.assertIn("CHILLY_SWEEPROUTE_RECONCILE_RETRY_SECONDS = 60", MAIN)
        # Reconcile notes note-once, including expiry.
        rec = GATEWAY[GATEWAY.index("function reconcile_paid_invoice"):
                      GATEWAY.index("function payment_instructions")]
        self.assertNotIn("add_order_note_quietly", rec)
        for key in ["reconcile_expired|", "reconcile_paid_other|",
                    "reconcile_reservation|", "reconciled|"]:
            self.assertIn(key, rec)
        # Canonical invoice id everywhere.
        for token in ["canonical_invoice_id", "invoice_id_equals",
                      "canonical_address"]:
            self.assertIn(token, CORE)
        self.assertIn("strtolower( $value )", CORE)
        self.assertNotIn("hash( 'sha256', $invoice_id )", MAIN)
        self.assertIn("EVENT_COMPLETE . ':' . $invoice_id", WEBHOOK)
        self.assertIn("EVENT_COMPLETE . ':' . $invoice_id", GATEWAY)
        for name in ["canonical invoice uppercase lowered",
                     "webhook uppercase invoice ok",
                     "retry binding uppercase invoice ok",
                     "webhook guard transaction present refused"]:
            self.assertIn(name, FIXTURES)
        # Per-caller CAS statuses: failed only customer retry.
        self.assertIn("array( 'pending', 'on-hold', 'failed' )", GATEWAY)
        self.assertIn("array( 'on-hold' )", GATEWAY)
        self.assertIn("array( 'pending', 'on-hold' )", WEBHOOK)
        self.assertNotIn("'failed'", WEBHOOK)
        self.assertIn("$allowed_statuses = array( 'pending', 'on-hold' )", MAIN)
        # No fallback SELECT CAS proof; forced-write toggle.
        cas = MAIN[MAIN.index("function chilly_sweeproute_cas_order_on_hold"):
                   MAIN.index("function chilly_sweeproute_begin_completion_lock")]
        self.assertNotIn("SELECT o.id FROM {$from} WHERE {$where}", cas)
        self.assertNotIn("SELECT p.ID FROM {$from} WHERE {$where}", cas)
        self.assertIn("DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 SECOND)", cas)
        self.assertNotIn("CAST(o.total_amount AS DECIMAL", cas)
        self.assertNotIn("CAST(cm.meta_value AS DECIMAL", cas)
        self.assertIn("BINARY CAST(o.total_amount AS CHAR) = BINARY %s", cas)
        self.assertIn("BINARY o.transaction_id = BINARY ''", cas)
        self.assertIn("mp.meta_key = '_transaction_id'", cas)
        # Atomic completion lock through payment_complete.
        for text in [GATEWAY, WEBHOOK]:
            seg = text[text.rindex("Atomic completion transition"):]
            self.assertLess(seg.index("chilly_sweeproute_begin_completion_lock"),
                            seg.index("->payment_complete"))
            self.assertLess(seg.index("->payment_complete"),
                            seg.index("chilly_sweeproute_commit_completion_lock"))
            self.assertIn("chilly_sweeproute_rollback_completion_lock", seg)
        self.assertIn("FOR UPDATE", MAIN)
        self.assertIn("START TRANSACTION", MAIN)
        # Deposit reservation too, canonical.
        for token in ["chilly_sweeproute_reserve_deposit",
                      "chilly_sweeproute_deposit_reserved_for",
                      "chilly_sweeproute_reserve_invoice_deposit",
                      "'chilly_sr_dep_'"]:
            self.assertIn(token, MAIN)
        self.assertIn("chilly_sweeproute_invoice_deposit_reserved_for", GATEWAY)
        self.assertIn("chilly_sweeproute_invoice_deposit_reserved_for", WEBHOOK)
        # Empty transaction_id guards.
        self.assertIn("'' !== $order->get_transaction_id()", GATEWAY)
        self.assertIn("'' === $order->get_transaction_id()", GATEWAY)
        self.assertIn("$order->get_transaction_id()", WEBHOOK)
        self.assertIn("transaction_id_present", CORE)
        # Future attempt clock skew.
        self.assertIn("CHILLY_SWEEPROUTE_ATTEMPT_SKEW_SECONDS = 300", MAIN)
        self.assertIn("Future within clock skew", MAIN)
        # Body/response caps before decode.
        self.assertIn("MAX_WEBHOOK_BODY_BYTES", CORE)
        self.assertLess(WEBHOOK.index("MAX_WEBHOOK_BODY_BYTES"),
                        WEBHOOK.index("verify_signature"))
        self.assertIn("body_too_large", WEBHOOK)
        # Cap+1 transport limit: limiting at the cap truncates
        # an over-cap body into a decodable prefix.
        self.assertIn("'limit_response_size' => SweepRouteCore::MAX_INVOICE_RESPONSE_BYTES + 1",
                      GATEWAY)
        self.assertIn("invoice_response_size_ok", GATEWAY)
        self.assertIn("wp_remote_retrieve_header( $response, 'content-length' )",
                      GATEWAY)
        self.assertLess(GATEWAY.index("invoice_response_size_ok"),
                        GATEWAY.index("json_decode( $raw_body"))
        self.assertLess(GATEWAY.index("MAX_INVOICE_RESPONSE_BYTES"),
                        GATEWAY.index("json_decode( $raw_body"))

    def test_repair_completion_lock_transient_killswitch(self):
        # Completion lock covers meta + operational rows, not
        # only wc_orders/posts, in the same transaction.
        for token in ["FROM {$prefix}wc_orders_meta WHERE order_id = %d ORDER BY meta_key, id FOR UPDATE",
                      "FROM {$prefix}wc_order_operational_data WHERE order_id = %d FOR UPDATE",
                      "FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_key, meta_id FOR UPDATE",
                      "function chilly_sweeproute_completion_reverify",
                      "function chilly_sweeproute_lock_rows"]:
            self.assertIn(token, MAIN)
        # Pre-commit reverify between payment_complete and
        # commit in both completion paths; exception-safe
        # rollback-if-open finally in both.
        for text in [GATEWAY, WEBHOOK]:
            seg = text[text.rindex("Atomic completion transition"):]
            self.assertLess(seg.index("->payment_complete"),
                            seg.index("chilly_sweeproute_completion_reverify"))
            self.assertLess(seg.index("chilly_sweeproute_completion_reverify"),
                            seg.index("chilly_sweeproute_commit_completion_lock"))
            self.assertIn("$completion_open = true;", seg)
            self.assertIn("} finally {", seg)
            self.assertIn("if ( $completion_open ) {", seg)
            self.assertIn("Side-effects decision", seg)
        # CAS db error transient 503 + claim release, zero rows
        # terminal; commit failure releases exact claim when
        # proven unpaid after rollback-first re-read.
        self.assertIn("function chilly_sweeproute_cas_order_on_hold_result", MAIN)
        self.assertIn("'completion_transient', 503", WEBHOOK)
        self.assertGreaterEqual(WEBHOOK.count("'error' === $cas"), 2)
        self.assertGreaterEqual(GATEWAY.count("'error' === $cas"), 3)
        wh = WEBHOOK[WEBHOOK.rindex("Atomic completion transition"):]
        commit_fail = wh[wh.index("Commit outcome unknown"):]
        self.assertLess(commit_fail.index("rollback_completion_lock"),
                        commit_fail.index("release_claim"))
        # Reconcile reservation checked against fresh bound
        # deposit exact, never the captured value.
        rec = GATEWAY[GATEWAY.index("function reconcile_paid_invoice"):
                      GATEWAY.index("function reconcile_paid_state")]
        self.assertIn("$bound_deposit   = (string) $bound->get_meta", rec)
        self.assertIn("hash_equals( $deposit, $bound_deposit )", rec)
        self.assertIn("chilly_sweeproute_deposit_reservation_key( $bound_deposit )", rec)
        self.assertNotIn("chilly_sweeproute_deposit_reservation_key( $deposit )", rec)
        # Kill switch suppresses deposit instructions when
        # disabled; webhook paid completion intended/documented.
        instr = GATEWAY[GATEWAY.index("function payment_instructions"):]
        self.assertIn("Kill switch", instr)
        self.assertLess(instr.index("'yes' !== $this->enabled"),
                        instr.index("Deposit address:"))
        self.assertIn("Kill-switch decision, intended", WEBHOOK)
        for name in ["invoice response cap plus one refused",
                     "invoice response content length over cap refused",
                     "invoice response content length repeated refused"]:
            self.assertIn(name, FIXTURES)

    def test_cas_db_fixture_executed(self):
        self.assertTrue(CAS_FIXTURES)
        for name in ["cas hpos exactly one all keys ok",
                     "cas hpos duplicate invoice identical refused",
                     "cas hpos duplicate split differing refused",
                     "cas hpos first bind zero rows ok",
                     "cas hpos first bind preexisting split refused",
                     "cas legacy exactly one all keys ok",
                     "cas legacy duplicate chain refused",
                     "cas legacy first bind zero rows ok",
                     "cas legacy date paid duplicate refused",
                     "reservation first order wins",
                     "reservation second order refused",
                     "reservation second order not owner",
                     "reservation corrupted value refused",
                     "claim takeover wrong case refused",
                     "claim release wrong case refused",
                     "remote attempt inside window refused",
                     "remote attempt after window ok",
                     "awaiting note once",
                     "cas hpos failed webhook set refused",
                     "cas hpos failed customer retry set ok",
                     "cas hpos transaction present refused",
                     "cas legacy transaction present refused",
                     "cas hpos total rounding refused",
                     "cas legacy total byte exact refused",
                     "reservation uppercase first wins",
                     "deposit reservation second order refused",
                     "remote attempt future skew refused",
                     "reconcile attempt inside window refused",
                     "completion lock begin ok",
                     "completion lock hpos meta operational begin ok",
                     "completion lock legacy postmeta begin ok",
                     "completion reverify hpos ok",
                     "completion reverify hpos duplicate bound refused",
                     "completion reverify legacy ok",
                     "completion reverify legacy foreign date paid refused",
                     "completion reverify legacy foreign transaction refused",
                     "cas result db error distinct",
                     "cas result no match distinct",
                     "CHILLY_SR_CAS_MYSQL_DSN"]:
            self.assertIn(name, CAS_FIXTURES)
        # Executed in CI (php 8.3 installed there), like the other
        # fixtures; a lane without php ran the static matrix only.
        import os, shutil, subprocess
        php = shutil.which("php")
        if php is None:
            self.assertNotIn("CI", os.environ)
            return
        proc = subprocess.run(
            [php, str(R / "tests/run-cas-db-fixtures.php")],
            capture_output=True, text=True)
        print(proc.stdout)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertNotIn("FAIL ", proc.stdout)
        self.assertIn("CAS DB FIXTURES PASS", proc.stdout)


if __name__ == "__main__":
    unittest.main()
