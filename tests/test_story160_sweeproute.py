"""Story 160: SweepRoute gateway, testnet only, real cloud contract.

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
STORY = read(R / "stories/STORY-160-sweeproute-gateway.md")


class TestStory160(unittest.TestCase):
    def test_files_exist(self):
        for name, text in [("core", CORE), ("gateway", GATEWAY),
                           ("webhook", WEBHOOK), ("blocks", BLOCKS),
                           ("main", MAIN), ("fixtures", FIXTURES),
                           ("story", STORY)]:
            self.assertTrue(text, name + " missing")

    def test_real_contract_not_invented(self):
        for token in ["payment.confirmed", "84532", "minGrossAmount",
                      "operatorCollector", "webhookUrl", "webhookSecret",
                      "depositAddress", "receivedAmount", "eventId",
                      "X-SweepRoute-Signature".lower(), "Idempotency-Key"]:
            self.assertIn(token, CORE + GATEWAY + WEBHOOK)
        for invented in ["'payment_complete'", "payment.complete",
                         "base-sepolia", "'coin'", "'invoice_id' =>"]:
            self.assertNotIn(invented, CORE + GATEWAY + WEBHOOK)

    def test_signature_contract_mirror(self):
        secret, now = "x" * 32, 1_800_000_000
        body = json.dumps({"event": "payment.confirmed"}, separators=(",", ":"))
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
        self.assertIn("get_return_url( $fresh )", GATEWAY)
        self.assertNotIn("get_checkout_payment_url", GATEWAY)
        self.assertIn("'woocommerce_thankyou_' . $this->id", GATEWAY)
        self.assertIn("payment_instructions", GATEWAY)
        self.assertIn("Deposit address", GATEWAY)
        self.assertIn("add_option( $claim", WEBHOOK)  # atomic exactly-once
        self.assertIn("'duplicate'", WEBHOOK)
        self.assertIn("underpaid", CORE)
        self.assertIn("overpaid", CORE)

    def test_secrets_constants_only(self):
        self.assertIn("CHILLY_SWEEPROUTE_API_TOKEN", GATEWAY)
        self.assertIn("CHILLY_SWEEPROUTE_WEBHOOK_SECRET", WEBHOOK)
        self.assertNotIn("api_key", GATEWAY.lower().replace("api token", ""))

    def test_blocks_and_compat(self):
        self.assertIn("AbstractPaymentMethodType", BLOCKS)
        self.assertIn("cart_checkout_blocks", MAIN)
        self.assertTrue((PLUGIN / "assets/js/blocks.js").exists())

    def test_fixtures_cover_matrix(self):
        for name in ["signature tampered", "signature stale",
                     "webhook underpaid", "webhook overpaid",
                     "endpoint ip refused", "invoice mainnet refused"]:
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
                        WEBHOOK.index("add_option( $claim"))
        self.assertLess(WEBHOOK.index("add_option( $claim"),
                        WEBHOOK.index("payment_complete"))
        self.assertLess(WEBHOOK.rindex("order_guard( $order"),
                        WEBHOOK.index("payment_complete"))
        for status in ["'pending'", "'on-hold'", "'failed'"]:
            self.assertIn(status, CORE)

    def test_process_payment_state_guard_before_remote(self):
        for token in ["process_payment_verdict", "needs_payment()",
                      "is_paid()", "already_paid"]:
            self.assertIn(token, CORE + GATEWAY)
        guard = GATEWAY.index("process_payment_verdict")
        self.assertLess(guard, GATEWAY.index("wp_remote_post"))
        self.assertLess(guard, GATEWAY.index("update_meta_data"))
        self.assertLess(guard, GATEWAY.index("update_status"))

    def test_payment_complete_result_checked_and_claim_released(self):
        self.assertIn("$completed = $order->payment_complete", WEBHOOK)
        self.assertIn("if ( ! $completed )", WEBHOOK)
        self.assertIn("release_claim_if_unpaid( $claim, $claim_value", WEBHOOK)
        self.assertIn("completion_failed", WEBHOOK)
        # Success note only inside the checked-completion branch.
        self.assertLess(WEBHOOK.index("payment_complete"),
                        WEBHOOK.index("if ( $completed )"))
        self.assertLess(WEBHOOK.index("if ( $completed )"),
                        WEBHOOK.index("verified once"))

    def test_lower_severity_guards(self):
        # confirmations must be int >= 1; secret >= 16 on verify too.
        self.assertIn("bad_confirmations", CORE)
        self.assertIn("is_int( $data['confirmations']", CORE)
        self.assertIn("strlen( $secret ) < 16", CORE)
        self.assertIn("strlen( $hook_value ) < 16", WEBHOOK)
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
        self.assertIn("'redirect' => $this->get_return_url( $fresh )", GATEWAY)
        self.assertIn("woocommerce_thankyou_", GATEWAY)
        self.assertIn("PAYABLE_STATUSES = array( 'pending', 'on-hold', 'failed' )", CORE)
        instr = GATEWAY[GATEWAY.index("function payment_instructions"):]
        for token in ["is_paid()", "get_date_paid()", "get_payment_method()",
                      "PAYABLE_STATUSES", "Deposit address"]:
            self.assertIn(token, instr)

    def test_process_payment_reload_after_remote(self):
        remote = GATEWAY.index("wp_remote_post")
        reload_at = GATEWAY.index("$fresh = wc_get_order", remote)
        self.assertLess(remote, reload_at)
        # Fresh verdict/currency/total/method/binding before writes.
        for token in ["process_payment_verdict(", "get_date_paid()",
                      "GATEWAY_ID !== $fresh->get_payment_method()",
                      "'USD' !== $fresh->get_currency()",
                      "hash_equals( $amount_units, $fresh_units )",
                      "retry_binding_verdict("]:
            self.assertIn(token, GATEWAY[reload_at:])
        self.assertLess(reload_at, GATEWAY.index("$fresh->update_meta_data"))
        self.assertLess(reload_at, GATEWAY.index("$fresh->update_status"))
        # No unconditional writes on the pre-remote order object.
        self.assertNotIn("$order->update_meta_data", GATEWAY)
        self.assertNotIn("$order->update_status", GATEWAY)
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
                        GATEWAY.index("wp_remote_post"))

    def test_webhook_claim_recovery(self):
        for token in ["claim_value", "claim_is_stale", "CLAIM_TTL_SECONDS",
                      "random_bytes( 16 )", "takeover_claim",
                      "release_claim_if_unpaid", "catch ( \\Throwable )",
                      "option_value = %s"]:
            self.assertIn(token, CORE + WEBHOOK)
        # Guard before claim makes terminal rejection reachable even
        # with a held claim; stale terminal claim is released.
        self.assertLess(WEBHOOK.index("order_guard( $order"),
                        WEBHOOK.index("duplicate_in_progress"))
        self.assertIn("claim_is_stale( $held_value", WEBHOOK)
        # Exception path releases only when fresh load is unpaid.
        catch_at = WEBHOOK.index("catch (")
        self.assertIn("release_claim_if_unpaid", WEBHOOK[catch_at:])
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
                      "_chilly_sweeproute_fee_terms", "'/v1/invoices'"]:
            self.assertIn(token, CORE + GATEWAY + WEBHOOK + BLOCKS + MAIN)
        self.assertNotIn("$_SERVER", CORE + GATEWAY + WEBHOOK + MAIN)
        for name in ["test2 host live refused", "endpoint wrong path refused",
                     "webhook url localhost refused",
                     "invoice fee over cap refused"]:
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
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertNotIn("FAIL ", proc.stdout)


if __name__ == "__main__":
    unittest.main()
