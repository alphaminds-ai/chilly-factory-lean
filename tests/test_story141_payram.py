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
           "currency": "USD", "token": "USDC", "network": "base", "expires_at": NOW + 900}


def classify(event, invoice=INVOICE, now=NOW):
    """Mirror of PayRamCore::classify contract for fixture checks."""
    if not isinstance(event, dict):
        return "rejected_malformed"
    for key in ("event_id", "reference", "amount_cents", "currency", "token", "network", "paid_at"):
        if key not in event:
            return "rejected_malformed"
    if not isinstance(event["amount_cents"], int) or isinstance(event["amount_cents"], bool):
        return "rejected_malformed"
    if not isinstance(event["event_id"], str) or not (1 <= len(event["event_id"]) <= 128):
        return "rejected_malformed"
    if event["reference"] != invoice["reference"]:
        return "review_unknown_invoice"
    if str(event["currency"]).upper() != invoice["currency"]:
        return "review_wrong_currency"
    if str(event["token"]).upper() != invoice["token"]:
        return "review_wrong_token"
    if str(event["network"]).lower() != invoice["network"]:
        return "review_wrong_network"
    if int(event["paid_at"]) > now + 300:
        return "review_future_paid_at"
    if int(event["paid_at"]) > invoice["expires_at"]:
        return "review_late"
    if event["amount_cents"] <= 0 or event["amount_cents"] < invoice["amount_cents"]:
        return "review_underpaid"
    if event["amount_cents"] > invoice["amount_cents"]:
        return "review_overpaid"
    return "credited"


def good_event(**over):
    event = {"event_id": "evt-1", "reference": "chilly-order-42", "amount_cents": 1400,
             "currency": "USD", "token": "USDC", "network": "base", "paid_at": NOW}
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


class Story141RepairFixtures(unittest.TestCase):
    """Review-repair bad fixtures: each defect from the FAIL verdict."""

    def test_wrong_token_and_currency_review(self):
        self.assertEqual(classify(good_event(token="USDT")), "review_wrong_token")
        self.assertEqual(classify(good_event(currency="EUR")), "review_wrong_currency")
        missing = {k: v for k, v in good_event().items() if k != "token"}
        self.assertEqual(classify(missing), "rejected_malformed")

    def test_future_paid_at_and_non_positive_amount(self):
        self.assertEqual(classify(good_event(paid_at=NOW + 301)), "review_future_paid_at")
        self.assertEqual(classify(good_event(amount_cents=0)), "review_underpaid")
        self.assertEqual(classify(good_event(amount_cents=-5)), "review_underpaid")

    def test_claim_state_machine_source(self):
        # Once per reference, claim-then-complete, malformed not burned.
        self.assertIn("creditedReferences", CORE)
        self.assertIn("function claim", CORE)
        self.assertIn("function complete", CORE)
        self.assertIn("Not recorded: the id is not burned", CORE)
        self.assertIn("UNIQUE KEY claim_reference", MAIN)
        self.assertIn("'claimed'", MAIN)
        self.assertIn("error_retry", CORE + MAIN)

    def test_http_base_and_status_source(self):
        self.assertIn("isValidApiBase", CORE)
        self.assertIn("PayRamHttp::isValidApiBase( chilly_payram_api_base() )", MAIN)
        self.assertIn("isSuccessStatus", CORE)
        self.assertIn("wp_remote_retrieve_response_code", MAIN)

    def test_webhook_bounds_and_settings_source(self):
        self.assertIn("MAX_BODY_BYTES", CORE + MAIN)
        self.assertIn("isValidEventId", CORE + MAIN)
        self.assertIn("'autoload'          => false", MAIN)
        sanitize = MAIN[MAIN.find("function chilly_payram_sanitize"):]
        self.assertIn("current_user_can( 'manage_options' )", sanitize[:600])

    def test_deposit_race_and_ledger_scope_source(self):
        self.assertIn("add_option( $lockKey", MAIN)
        self.assertIn("add_user_meta( $accountId, $metaKey, $address, true )", MAIN)
        self.assertIn("No ledger entry is built", MAIN + CORE)
        self.assertIn("dry_run_proof", MAIN)


class Story141RepairRound2Fixtures(unittest.TestCase):
    """Re-review FAIL on e816f4c: four remaining defects."""

    def test_null_claim_reference_omitted_not_empty_string(self):
        # Defect 1: null with %s stores '' and poisons the unique key.
        self.assertIn("class PayRamEventInsert", CORE)
        self.assertIn("if ( null !== $claimReference )", CORE)
        self.assertIn("PayRamEventInsert::build(", MAIN)
        self.assertNotIn("'claim_reference' => $claimReference", MAIN)
        self.assertIn("claim_reference VARCHAR(191) NULL DEFAULT NULL", MAIN)
        self.assertIn("SET claim_reference = NULL WHERE claim_reference = ''", MAIN)
        fixtures = (PLUGIN / "tests/run-fixtures.php").read_text()
        self.assertIn("two null-claim rows both insert", fixtures)
        self.assertIn("empty-string claim would collide (old bug)", fixtures)

    def test_atomic_paying_gate_and_stale_reclaim_source(self):
        # Defect 2: concurrent same-event deliveries, one payer only.
        self.assertIn("function chilly_payram_begin_paying", MAIN)
        self.assertIn("'state'     => 'paying'", MAIN)
        self.assertIn("'state'    => 'claimed'", MAIN)  # conditional update
        self.assertIn("paying_at DATETIME NULL DEFAULT NULL", MAIN)
        self.assertIn("PAYING_STALE_SECONDS = 120", CORE)
        self.assertIn("paying_at IS NULL OR paying_at < %s", MAIN)
        self.assertIn("function chilly_payram_release_paying", MAIN)
        self.assertIn("paying_at = NULL", MAIN)
        # Mark credited only from the paying winner state.
        mark = MAIN[MAIN.find("function chilly_payram_mark_credited"):]
        self.assertIn("'state'    => 'paying'", mark[:700])
        # payment_complete sits after the paying gate.
        self.assertLess(MAIN.find("chilly_payram_begin_paying( $eventId )"),
                        MAIN.find("$order->payment_complete"))
        fixtures = (PLUGIN / "tests/run-fixtures.php").read_text()
        self.assertIn("concurrent same-event loser retries, never pays", fixtures)
        self.assertIn("stale paying reclaim resumes", fixtures)
        self.assertIn("claimed cannot complete, only paying", fixtures)

    def test_invoice_amount_compared_with_order_total(self):
        # Defect 3: exact-to-meta must not pay a different amount due.
        self.assertIn("review_amount_mismatch", CORE)
        self.assertIn("function centsFromDecimalString", CORE)
        self.assertIn("matchesOrderTotal( (string) $order->get_total() )", MAIN)
        self.assertLess(MAIN.find("matchesOrderTotal"),
                        MAIN.find("$order->payment_complete"))
        self.assertIn("function get_total", (R / "stubs/woocommerce.php").read_text())

    def test_order_total_cents_string_math_fixtures(self):
        # Mirror of centsFromDecimalString contract: no float math.
        def cents(total):
            total = total.strip()
            if not total or total[0] in "+-" or "," in total:
                return None
            whole, dot, frac = total.partition(".")
            if not whole.isdigit() or (dot and not frac.isdigit()):
                return None
            if len(frac) > 2 and frac[2:].strip("0"):
                return None
            return int(whole) * 100 + int((frac[:2]).ljust(2, "0") or "0")

        self.assertEqual(cents("14.00"), 1400)
        self.assertEqual(cents("14"), 1400)
        self.assertEqual(cents("14.5"), 1450)
        self.assertEqual(cents("14.500"), 1450)
        self.assertEqual(cents("14.000"), 1400)
        self.assertIsNone(cents("14.005"))  # sub-cent: review, not rounded
        self.assertIsNone(cents("-14.00"))
        self.assertIsNone(cents("1,400.00"))
        self.assertIsNone(cents(""))
        self.assertNotEqual(cents("15.00"), INVOICE["amount_cents"])

    def test_disabled_connector_webhook_fails_closed(self):
        # Defect 4: enabled=0 means 503, no DB write, no order note.
        self.assertIn("function chilly_payram_is_enabled", MAIN)
        webhook = MAIN[MAIN.find("function chilly_payram_webhook"):]
        gate = webhook.find("if ( ! chilly_payram_is_enabled() )")
        self.assertGreaterEqual(gate, 0)
        self.assertLess(gate, webhook.find("chilly_payram_record_event"))
        self.assertLess(gate, webhook.find("add_order_note"))
        self.assertIn("503", webhook[gate:gate + 400])
        # Dry-run proof requires dry-run on, not merely live blocked.
        self.assertIn(
            "if ( ! chilly_payram_live_calls_allowed() && ! chilly_payram_is_dry_run() )",
            MAIN)


if __name__ == "__main__":
    unittest.main()
