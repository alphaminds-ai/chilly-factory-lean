import pathlib, shutil, subprocess, unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
CORE_PATH = ROOT / "wp-content/plugins/example-hello-v2/src/RefundCancelRevoke.php"
CORE = CORE_PATH.read_text() if CORE_PATH.exists() else ""
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
STORY = (ROOT / "stories/STORY-165-refund-cancel-revoke.md").read_text()
PHP = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")


def php(code):
    return subprocess.run([PHP, "-r", code], capture_output=True, text=True, cwd=ROOT)


class T(unittest.TestCase):
    def test_pure_validation_and_authorisation(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/RefundCancelRevoke.php';"
            "use ChillyLean\\RefundCancelRevoke as R;"
            # Request validation: allowlisted operations, real
            # positive ints, USD only, revoke amount zero.
            "echo R::validateRequest('cancel', 9, 7, 1000, 'USD', 'key-165-a')->isOk() ? 'ok;' : 'bad;';"
            "echo R::validateRequest('refund', 9, 7, 1000, 'USD', 'key-165-a')->isOk() ? 'ok;' : 'bad;';"
            "echo R::validateRequest('revoke', 9, 7, 0, 'USD', 'key-165-a')->isOk() ? 'ok;' : 'bad;';"
            "foreach (['release', 'capture', 'REFUND', '', null, 1] as $bad) {"
            "  echo !R::validateRequest($bad, 9, 7, 1000, 'USD', 'key-165-a')->isOk() ? 'oinv;' : 'bad;'; }"
            "foreach ([9.0, '9', true, 0, -1, null] as $bad) {"
            "  echo !R::validateRequest('cancel', $bad, 7, 1000, 'USD', 'key-165-a')->isOk() ? 'binv;' : 'bad;'; }"
            "foreach ([7.0, '7', false, 0, -2, null] as $bad) {"
            "  echo !R::validateRequest('cancel', 9, $bad, 1000, 'USD', 'key-165-a')->isOk() ? 'winv;' : 'bad;'; }"
            "foreach ([1000.5, '1000', true, 0, -5, null] as $bad) {"
            "  echo !R::validateRequest('cancel', 9, 7, $bad, 'USD', 'key-165-a')->isOk() ? 'ainv;' : 'bad;'; }"
            "echo !R::validateRequest('revoke', 9, 7, 1, 'USD', 'key-165-a')->isOk() ? 'rinv;' : 'bad;';"
            "echo !R::validateRequest('cancel', 9, 7, 1000, 'EUR', 'key-165-a')->isOk() ? 'cinv;' : 'bad;';"
            "echo !R::validateRequest('cancel', 9, 7, 1000, 'USD', 'short')->isOk() ? 'kinv;' : 'bad;';"
            "echo !R::validateRequest('cancel', 9, 7, PHP_INT_MAX, 'USD', 'key-165-a')->isOk() ? 'ovf;' : 'bad;';"
            # Authorisation: owner or admin, never another user.
            "echo R::authorize(7, ['chilly_reseller'], false, 7) ? 'own;' : 'bad;';"
            "echo R::authorize(7, ['customer'], false, 7) ? 'cust;' : 'bad;';"
            "echo R::authorize(1, ['administrator'], true, 7) ? 'adm;' : 'bad;';"
            "echo !R::authorize(8, ['chilly_reseller'], false, 7) ? 'other;' : 'bad;';"
            "echo !R::authorize(0, [], false, 7) ? 'anon;' : 'bad;';"
            "echo !R::authorize(1, ['administrator'], 'yes', 7) ? 'captype;' : 'bad;';"
            "echo !R::authorize(7, 'chilly_reseller', false, 7) ? 'roletype;' : 'bad;';"
            # Deterministic delegated cancel key and hash binding.
            "echo ('story165-cancel-booking-9' === R::bookingCancelKey(9)) ? 'key;' : 'bad;';"
            "$a = ['operation' => 'refund', 'booking_id' => 9, 'wallet_user_id' => 7,"
            "  'amount_cents' => 1000, 'currency' => 'USD', 'idempotency_key' => 'key-165-a'];"
            "$b = $a; $b['amount_cents'] = 1001;"
            "$c = $a; $c['operation'] = 'cancel';"
            "$d = $a; $d['booking_id'] = 10;"
            "echo R::payloadHash($a, 7) !== R::payloadHash($b, 7) ? 'hash;' : 'bad;';"
            "echo R::payloadHash($a, 7) !== R::payloadHash($c, 7) ? 'hash2;' : 'bad;';"
            "echo R::payloadHash($a, 7) !== R::payloadHash($d, 7) ? 'hash3;' : 'bad;';"
            "echo R::payloadHash($a, 7) !== R::payloadHash($a, 1) ? 'hash4;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "ok;" * 3 + "oinv;" * 6 + "binv;" * 6 + "winv;" * 6 + "ainv;" * 6
            + "rinv;cinv;kinv;ovf;"
            "own;cust;adm;other;anon;captype;roletype;"
            "key;hash;hash2;hash3;hash4;",
            r.stderr,
        )

    def test_eligibility_state_machine(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/RefundCancelRevoke.php';"
            "use ChillyLean\\RefundCancelRevoke as R;"
            # Cancel: unused reserved only, never provisioned.
            "echo '' === R::eligibility('cancel', 'reserved', '', []) ? 'cok;' : 'bad;';"
            "echo '' === R::eligibility('cancel', 'reserved', 'failed', []) ? 'cok2;' : 'bad;';"
            "echo 'booking_provisioned' === R::eligibility('cancel', 'reserved', 'succeeded', []) ? 'cprov;' : 'bad;';"
            "echo 'booking_captured' === R::eligibility('cancel', 'captured', '', []) ? 'ccap;' : 'bad;';"
            "echo 'already_cancelled' === R::eligibility('cancel', 'released', '', []) ? 'crel;' : 'bad;';"
            "echo 'booking_not_cancellable' === R::eligibility('cancel', 'unknown', '', []) ? 'cunk;' : 'bad;';"
            # Refund: captured and not provisioned only.
            "echo '' === R::eligibility('refund', 'captured', '', []) ? 'rok;' : 'bad;';"
            "echo '' === R::eligibility('refund', 'captured', 'dead-letter', []) ? 'rok2;' : 'bad;';"
            "echo 'booking_provisioned' === R::eligibility('refund', 'captured', 'succeeded', []) ? 'rprov;' : 'bad;';"
            "echo 'booking_not_captured' === R::eligibility('refund', 'reserved', '', []) ? 'rres;' : 'bad;';"
            "echo 'booking_released' === R::eligibility('refund', 'released', '', []) ? 'rrel;' : 'bad;';"
            "echo 'booking_not_refundable' === R::eligibility('refund', 'unknown', '', []) ? 'runk;' : 'bad;';"
            # Revoke: fixture-provisioned only.
            "echo '' === R::eligibility('revoke', 'captured', 'succeeded', []) ? 'vok;' : 'bad;';"
            "echo 'booking_not_provisioned' === R::eligibility('revoke', 'captured', '', []) ? 'vnone;' : 'bad;';"
            "echo 'booking_not_provisioned' === R::eligibility('revoke', 'reserved', 'retryable', []) ? 'vretry;' : 'bad;';"
            # Applied actions dominate every later operation.
            "foreach (['cancel', 'refund', 'revoke'] as $op) {"
            "  echo 'already_refunded' === R::eligibility($op, 'captured', '', ['refund']) ? 'aref;' : 'bad;'; }"
            "foreach (['cancel', 'refund', 'revoke'] as $op) {"
            "  echo 'already_cancelled' === R::eligibility($op, 'reserved', '', ['cancel']) ? 'acan;' : 'bad;'; }"
            "echo 'booking_revoked' === R::eligibility('cancel', 'captured', 'succeeded', ['revoke']) ? 'vcan;' : 'bad;';"
            "echo 'booking_revoked' === R::eligibility('refund', 'captured', 'succeeded', ['revoke']) ? 'vref;' : 'bad;';"
            "echo 'invalid_operation' === R::eligibility('release', 'reserved', '', []) ? 'iop;' : 'bad;';"
            # Effective state and state-after names.
            "echo 'refunded' === R::effectiveState('captured', ['refund']) ? 'eref;' : 'bad;';"
            "echo 'cancelled' === R::effectiveState('released', ['cancel']) ? 'ecan;' : 'bad;';"
            "echo 'reserved' === R::effectiveState('reserved', []) ? 'ekeep;' : 'bad;';"
            "echo 'cancelled' === R::stateAfter('cancel') ? 'sacan;' : 'bad;';"
            "echo 'refunded' === R::stateAfter('refund') ? 'saref;' : 'bad;';"
            "echo 'revoked' === R::stateAfter('revoke') ? 'sarev;' : 'bad;';"
            "echo '' === R::stateAfter('release') ? 'sanone;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "cok;cok2;cprov;ccap;crel;cunk;"
            "rok;rok2;rprov;rres;rrel;runk;"
            "vok;vnone;vretry;" + "aref;" * 3 + "acan;" * 3
            + "vcan;vref;iop;eref;ecan;ekeep;sacan;saref;sarev;sanone;",
            r.stderr,
        )

    def test_refund_legs_and_redaction_every_view(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/RefundCancelRevoke.php';"
            "use ChillyLean\\RefundCancelRevoke as R;"
            # Refund legs are balanced and reverse the capture.
            "$legs = R::legs('refund', 7, 1000);"
            "echo 0 === array_sum(array_column($legs, 'cents')) ? 'bal;' : 'bad;';"
            "echo ('revenue' === $legs[0]['account'] && -1000 === $legs[0]['cents']"
            "  && 'wallet:user' === $legs[1]['account'] && 7 === $legs[1]['user_id']"
            "  && 1000 === $legs[1]['cents']) ? 'legs;' : 'bad;';"
            "echo [] === R::legs('cancel', 7, 1000) ? 'nolegs;' : 'bad;';"
            "echo [] === R::legs('revoke', 7, 0) ? 'nolegs2;' : 'bad;';"
            "echo 'refund' === R::journalKind('refund') ? 'kind;' : 'bad;';"
            "echo '' === R::journalKind('cancel') ? 'kind2;' : 'bad;';"
            # The public view is allowlisted and poison-proof.
            "$view = R::publicView(['state' => 'applied', 'operation' => 'revoke',"
            "  'booking_id' => 9, 'action_id' => 3, 'journal_id' => 0,"
            "  'amount_cents' => 0, 'booking_state' => 'revoked',"
            "  'reference' => 'fixture-ref-9', 'reason' => '',"
            "  'secretKey' => 'syn-p1', 'wholesaleCost' => 111,"
            "  'activationCode' => 'syn-p2']);"
            "$json = json_encode($view);"
            "foreach (['syn-p1', 'syn-p2', 'secretKey', 'wholesaleCost', 'activationCode'] as $needle) {"
            "  echo false === strpos($json, $needle) ? 'redacted;' : 'bad;'; }"
            "echo (['state','operation','booking_id','action_id','journal_id','amount_cents','booking_state','reference','reason']"
            "  === array_keys($view)) ? 'viewkeys;' : 'bad;';"
            "$poison = R::publicView(['state' => 'applied', 'operation' => 'refund',"
            "  'reference' => 'syn-p1', 'reason' => 'syn-p2', 'booking_id' => '9',"
            "  'booking_state' => 'syn-p3']);"
            "echo ('' === $poison['reference'] && '' === $poison['reason']"
            "  && 0 === $poison['booking_id'] && '' === $poison['booking_state']) ? 'poison;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "bal;legs;nolegs;nolegs2;kind;kind2;" + "redacted;" * 5 + "viewkeys;poison;",
            r.stderr,
        )

    def test_schema_actions_audit_unique(self):
        for s in ["SCHEMA_VERSION = 1",
                  "chilly_refund_actions", "chilly_refund_audit",
                  "UNIQUE KEY idempotency_key (idempotency_key)",
                  "UNIQUE KEY booking_operation (booking_id, operation)",
                  "state VARCHAR(16) NOT NULL", "journal_id BIGINT UNSIGNED NOT NULL",
                  "reference VARCHAR(64) NOT NULL", "reason VARCHAR(32) NOT NULL",
                  "chilly_refund_schema_version", "dbDelta"]:
            self.assertIn(s, PLUGIN + CORE)

    def test_wp_layer_delegates_cancel_and_locks_refund_revoke(self):
        cancel = PLUGIN.split("function chilly_refund_cancel_cancel(")[1].split(
            "function chilly_refund_cancel_refund(")[0]
        # Cancel delegates the release; it never posts a journal.
        self.assertIn("chilly_order_booking_apply(", cancel)
        self.assertIn("bookingCancelKey", cancel)
        self.assertIn("'release'", cancel)
        for s in ["INSERT INTO $journals", "INSERT INTO $legs_table",
                  "balance_cents = balance_cents"]:
            self.assertNotIn(s, cancel)
        refund = PLUGIN.split("function chilly_refund_cancel_refund(")[1].split(
            "function chilly_refund_cancel_revoke(")[0]
        self.assertIn("START TRANSACTION", refund)
        self.assertIn("FROM $bookings WHERE id = %d FOR UPDATE", refund)
        self.assertIn("FROM $attempts WHERE booking_id = %d FOR UPDATE", refund)
        self.assertIn("balanceAllows( 'refund'", refund)
        self.assertIn("reverses_journal_id", refund)
        self.assertIn("state = 'refunded'", refund)
        self.assertIn("booking_refund", refund)
        # Reversal guard: capture journal must exist, be a USD
        # capture of the exact amount, and not be reversed yet.
        self.assertIn("capture_not_reversible", refund)
        self.assertIn("kind IN ('refund', 'correction')", refund)
        # Idempotency replay is settled before the guard, or
        # the first refund's own reversal journal would refuse
        # its own replay instead of returning duplicate.
        self.assertLess(refund.index("WHERE idempotency_key = %s FOR UPDATE"),
                        refund.index("capture_not_reversible"))
        # Cancel crash recovery and the locked recheck.
        self.assertIn("booking_claims", cancel)
        self.assertIn("FROM $lock_bookings WHERE id = %d FOR UPDATE", cancel)
        self.assertIn("FROM $lock_attempts WHERE booking_id = %d FOR UPDATE", cancel)
        # Duplicate replay only ever serves an applied row.
        duplicate = PLUGIN.split("function chilly_refund_cancel_duplicate(")[1].split(
            "function chilly_refund_cancel_context(")[0]
        self.assertIn("claim_not_applied", duplicate)
        revoke = PLUGIN.split("function chilly_refund_cancel_revoke(")[1].split(
            "function chilly_refund_cancel_apply(")[0]
        self.assertIn("FROM $attempts WHERE booking_id = %d FOR UPDATE", revoke)
        # Revoke never rewrites the attempt row and moves no money.
        self.assertNotIn("UPDATE $attempts", revoke)
        for s in ["INSERT INTO $journals", "balance_cents = balance_cents",
                  "fixtureProvision", "wp_remote"]:
            self.assertNotIn(s, revoke)

    def test_audit_append_only_and_no_public_trigger(self):
        self.assertNotIn("register_rest_route", PLUGIN)
        self.assertNotIn("wp_ajax_nopriv", PLUGIN)
        self.assertNotIn("admin_post_chilly_refund", PLUGIN)
        self.assertNotRegex(CORE, r"(?i)wp_remote|curl_|payram|ESIMACCESS_SECRET")
        self.assertNotRegex(PLUGIN, r"(?i)(DELETE FROM|UPDATE)\s+\$audit_table[^;]*refund")
        boundary = PLUGIN.split(
            "function chilly_refund_cancel_apply_current_user")[1].split(
            "function chilly_refund_cancel_proof")[0]
        self.assertIn("wp_get_current_user()", boundary)
        self.assertIn("current_user_can( 'manage_options' )", boundary)

    def test_proof_fixtures_and_smoke(self):
        for s in ["story165-proof-credit", "story165-proof-stock",
                  "story165-proof-reserve-one", "story165-proof-capture-two",
                  "story165-proof-cancel-one", "story165-proof-refund-two",
                  "story165-proof-revoke-three", "story165-proof-cancel-unknown",
                  "story165-proof-reserve-six", "story165-proof-cancel-six",
                  "innodb_lock_wait_timeout = 2",
                  "98000 === $balance", "data-refund-cancel-proof",
                  "data-recovered"]:
            self.assertIn(s, PLUGIN)
        for s in ["data-refund-cancel-proof", "refundCancelProof",
                  'refundCancel.cancelled !== "1"', 'refundCancel.refunded !== "1"',
                  'refundCancel.revoked !== "1"', 'refundCancel.duplicate !== "4"',
                  'refundCancel.refused !== "6"', 'refundCancel.forbidden !== "1"',
                  'refundCancel.invalid !== "3"', 'refundCancel.mismatch !== "2"',
                  'refundCancel.conservation !== "1"', 'refundCancel.recovered !== "1"',
                  'refundCancel.audit !== "3"']:
            self.assertIn(s, SMOKE + PLUGIN)

    def test_story_contract(self):
        for s in ["Story 165", "Issue 256", "dry-run", "test2 only", "live",
                  "Ask Check Decide Save Pick", "exactly once",
                  "No real refund", "2026-12-28 23:22 Asia/Dubai",
                  "Fixture proof is not live"]:
            self.assertIn(s, STORY)


if __name__ == "__main__":
    unittest.main()
