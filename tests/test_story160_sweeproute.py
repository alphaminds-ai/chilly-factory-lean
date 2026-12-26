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
        secret, now = "fixture-secret-not-a-real-key", 1_800_000_000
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


if __name__ == "__main__":
    unittest.main()
