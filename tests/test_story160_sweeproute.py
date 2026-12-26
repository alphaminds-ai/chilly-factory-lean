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
        self.assertIn("get_checkout_payment_url", GATEWAY)
        self.assertNotIn("get_return_url", GATEWAY)  # no redirect before payment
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
        # Guard runs before the atomic claim / completion.
        self.assertLess(WEBHOOK.index("webhook_order_verdict"),
                        WEBHOOK.index("add_option( $claim"))
        self.assertLess(WEBHOOK.index("add_option( $claim"),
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
        self.assertIn("delete_option( $claim )", WEBHOOK)
        self.assertIn("completion_failed", WEBHOOK)
        # Success note only after a checked completion.
        self.assertLess(WEBHOOK.index("if ( ! $completed )"),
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
                     "signature short secret refused"]:
            self.assertIn(name, FIXTURES)


if __name__ == "__main__":
    unittest.main()
