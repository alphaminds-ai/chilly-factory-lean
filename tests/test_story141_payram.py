"""Story 141: PayRam connector skeleton, dry-run/testnet only.

Bad fixtures first: every unsafe webhook must land in review or
rejection, never credit. PHP core is checked statically here (no php
binary on this lane); the same fixtures ship as a runnable PHP script
in the plugin tests folder for CI/local php runs.
"""
import hashlib
import hmac
import json
import pathlib
import unittest

R = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = R / "wp-content/plugins/chilly-payram"
CORE = (PLUGIN / "src/PayRamCore.php").read_text() if (PLUGIN / "src/PayRamCore.php").exists() else ""
MAIN = (PLUGIN / "chilly-payram.php").read_text() if (PLUGIN / "chilly-payram.php").exists() else ""
STORY = (R / "stories/STORY-141-payram-connector-dry-run.md").read_text() \
    if (R / "stories/STORY-141-payram-connector-dry-run.md").exists() else ""

NOW = 1_800_000_000
FIXTURE_VALUE = "fixture-value-not-a-real-key"
INVOICE = {"reference": "chilly-order-42", "order_id": 42, "amount_cents": 1400,
           "currency": "USD", "network": "base", "expires_at": NOW + 900}


def classify(event, invoice=INVOICE, now=NOW):
    """Mirror of PayRamCore::classify contract for fixture checks."""
    if not isinstance(event, dict):
        return "rejected_malformed"
    for key in ("event_id", "reference", "amount_cents", "network", "paid_at"):
        if key not in event:
            return "rejected_malformed"
    if not isinstance(event["amount_cents"], int) or isinstance(event["amount_cents"], bool):
        return "rejected_malformed"
    if event["reference"] != invoice["reference"]:
        return "review_unknown_invoice"
    if str(event["network"]).lower() != invoice["network"]:
        return "review_wrong_network"
    if int(event["paid_at"]) > invoice["expires_at"]:
        return "review_late"
    if event["amount_cents"] < invoice["amount_cents"]:
        return "review_underpaid"
    if event["amount_cents"] > invoice["amount_cents"]:
        return "review_overpaid"
    return "credited"


def good_event(**over):
    event = {"event_id": "evt-1", "reference": "chilly-order-42", "amount_cents": 1400,
             "network": "base", "paid_at": NOW}
    event.update(over)
    return event


class Story141Fixtures(unittest.TestCase):
    def test_exact_payment_credits(self):
        self.assertEqual(classify(good_event()), "credited")

    def test_bad_fixtures_never_credit(self):
        cases = {
            "underpaid": good_event(amount_cents=1399),
            "overpaid": good_event(amount_cents=1401),
            "late": good_event(paid_at=NOW + 901),
            "wrong_network": good_event(network="tron"),
            "unknown_invoice": good_event(reference="chilly-order-99"),
            "float_amount": good_event(amount_cents=14.00),
            "string_amount": good_event(amount_cents="1400"),
            "bool_amount": good_event(amount_cents=True),
            "missing_event_id": {k: v for k, v in good_event().items() if k != "event_id"},
            "not_a_dict": "evt-1",
            "empty": {},
        }
        for name, event in cases.items():
            with self.subTest(name=name):
                self.assertNotEqual(classify(event), "credited")

    def test_signature_fixture_hmac(self):
        body = json.dumps(good_event(), separators=(",", ":")).encode()
        sig = hmac.new(FIXTURE_VALUE.encode(), str(NOW).encode() + b"." + body,
                       hashlib.sha256).hexdigest()
        self.assertEqual(len(sig), 64)
        bad = hmac.new(b"wrong", str(NOW).encode() + b"." + body, hashlib.sha256).hexdigest()
        self.assertNotEqual(sig, bad)


class Story141SourceGuards(unittest.TestCase):
    def test_files_exist(self):
        self.assertTrue(CORE, "src/PayRamCore.php missing")
        self.assertTrue(MAIN, "chilly-payram.php missing")
        self.assertIn("Story 141", STORY)

    def test_core_states_and_fail_closed(self):
        for state in ("credited", "duplicate", "review_underpaid", "review_overpaid",
                      "review_late", "review_wrong_network", "review_unknown_invoice",
                      "rejected_signature", "rejected_malformed"):
            self.assertIn(state, CORE)
        self.assertIn("hash_equals", CORE)
        self.assertIn("'' === $secret", CORE)  # empty secret fails closed
        self.assertIn("is_int", CORE)  # float/string amounts rejected, no coercion

    def test_dry_run_and_live_call_guards(self):
        self.assertIn("CHILLY_PAYRAM_ALLOW_LIVE_CALLS", MAIN)
        self.assertIn("dry_run", MAIN)
        # payment_complete must sit behind the live guard, never bare.
        idx = MAIN.find("payment_complete")
        self.assertGreater(idx, 0)
        self.assertIn("live_calls_allowed", MAIN[:idx])

    def test_secrets_never_echoed_or_hardcoded(self):
        for name in ("CHILLY_PAYRAM_API_KEY", "CHILLY_PAYRAM_WEBHOOK_SECRET",
                     "CHILLY_PAYRAM_API_BASE"):
            self.assertIn(name, MAIN)
        self.assertIn("leave blank to keep", MAIN)
        self.assertNotIn(FIXTURE_VALUE, MAIN + CORE)

    def test_idempotency_unique_event(self):
        self.assertIn("UNIQUE KEY event_id", MAIN)
        self.assertIn("duplicate", MAIN)

    def test_settings_capability_and_nonce(self):
        self.assertIn("manage_options", MAIN)
        self.assertIn("settings_fields", MAIN)
        self.assertIn("register_setting", MAIN)


if __name__ == "__main__":
    unittest.main()
