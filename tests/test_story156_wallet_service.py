import pathlib, shutil, subprocess, unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
CORE_PATH = ROOT / "wp-content/plugins/example-hello-v2/src/WalletService.php"
CORE = CORE_PATH.read_text() if CORE_PATH.exists() else ""
LEDGER = (ROOT / "wp-content/plugins/example-hello-v2/src/DoubleEntryLedger.php").read_text()
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
STORY = (ROOT / "stories/STORY-156-wallet-service.md").read_text()
PHP = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")


def php(code):
    r = subprocess.run([PHP, "-r", code], capture_output=True, text=True, cwd=ROOT)
    return r


class T(unittest.TestCase):
    def test_pure_fixtures_bad_amounts_and_matrix(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/WalletService.php';"
            "use ChillyLean\\WalletService as W;"
            "$v = static fn($amt) => W::validateRequest('credit', 7, $amt, 'USD', 'fixture-key-1', 0, 0);"
            "echo $v(100)->isOk() ? 'ok;' : 'bad;';"
            "foreach ([100.0, 10.5, '100', true, false, 0, -5, null] as $bad) {"
            "  $r = $v($bad); echo (!$r->isOk() && 'invalid amount' === $r->error()) ? 'inv;' : 'bad;'; }"
            "$r = $v(W::MAX_CENTS + 1); echo (!$r->isOk() && 'amount overflow' === $r->error()) ? 'ovf;' : 'bad;';"
            "echo $v(W::MAX_CENTS)->isOk() ? 'max;' : 'bad;';"
            # Currency, key, operation and reference shape.
            "echo !W::validateRequest('credit', 7, 100, 'EUR', 'fixture-key-1', 0, 0)->isOk() ? 'cur;' : 'bad;';"
            "echo !W::validateRequest('credit', 7, 100, 'USD', 'short', 0, 0)->isOk() ? 'key;' : 'bad;';"
            "echo !W::validateRequest('payout', 7, 100, 'USD', 'fixture-key-1', 0, 0)->isOk() ? 'op;' : 'bad;';"
            "echo !W::validateRequest('release', 7, 100, 'USD', 'fixture-key-1', 0, 0)->isOk() ? 'rel;' : 'bad;';"
            "echo W::validateRequest('release', 7, 100, 'USD', 'fixture-key-1', 3, 0)->isOk() ? 'relok;' : 'bad;';"
            "echo !W::validateRequest('refund', 7, 100, 'USD', 'fixture-key-1', 0, 0)->isOk() ? 'ref;' : 'bad;';"
            "echo W::validateRequest('refund', 7, 100, 'USD', 'fixture-key-1', 0, 9)->isOk() ? 'refok;' : 'bad;';"
            "echo !W::validateRequest('debit', '7', 100, 'USD', 'fixture-key-1', 0, 0)->isOk() ? 'uid;' : 'bad;';"
            # Authorisation matrix: admin credit/refund, owner spend, others no.
            "echo W::authorize(1, ['administrator'], true, 'credit', 7) ? 'adm;' : 'bad;';"
            "echo !W::authorize(7, ['chilly_reseller'], false, 'credit', 7) ? 'nocredit;' : 'bad;';"
            "echo !W::authorize(7, ['chilly_reseller'], false, 'refund', 7) ? 'norefund;' : 'bad;';"
            "echo W::authorize(7, ['chilly_reseller'], false, 'debit', 7) ? 'own;' : 'bad;';"
            "echo W::authorize(7, ['customer'], false, 'hold', 7) ? 'ownhold;' : 'bad;';"
            "echo !W::authorize(8, ['chilly_reseller'], false, 'debit', 7) ? 'other;' : 'bad;';"
            "echo !W::authorize(0, [], false, 'debit', 7) ? 'anon;' : 'bad;';"
            "echo !W::authorize(1, ['administrator'], 'yes', 'credit', 7) ? 'captype;' : 'bad;';"
            "echo !W::authorize(7, 'chilly_reseller', false, 'debit', 7) ? 'roletype;' : 'bad;';"
            # Balanced legs and deltas per operation.
            "foreach (['credit','debit','hold','release','refund'] as $op) {"
            "  $legs = W::legs($op, 7, 500); $sum = 0;"
            "  foreach ($legs as $leg) { $sum += $leg['cents']; }"
            "  echo (2 === count($legs) && 0 === $sum) ? $op . ';' : 'bad;'; }"
            "echo (500 === W::availableDelta('credit', 500) && -500 === W::availableDelta('hold', 500)"
            "  && 500 === W::availableDelta('release', 500)) ? 'delta;' : 'bad;';"
            # Balance guards: insufficient, overflow, corrupt balance.
            "echo W::balanceAllows('debit', 500, 500)->isOk() ? 'exact;' : 'bad;';"
            "$r = W::balanceAllows('hold', 499, 500); echo (!$r->isOk() && 'insufficient' === $r->error()) ? 'ins;' : 'bad;';"
            "$r = W::balanceAllows('credit', W::MAX_CENTS, 1); echo (!$r->isOk() && 'overflow' === $r->error()) ? 'bovf;' : 'bad;';"
            "echo !W::balanceAllows('debit', -1, 1)->isOk() ? 'neg;' : 'bad;';"
            # Payload hash: any field change changes identity.
            "$base = W::validateRequest('debit', 7, 500, 'USD', 'fixture-key-1', 0, 0)->value();"
            "$h = W::payloadHash($base);"
            "foreach (['amount_cents' => 501, 'wallet_user_id' => 8, 'operation' => 'hold'] as $k => $val) {"
            "  $alt = $base; $alt[$k] = $val; echo W::payloadHash($alt) !== $h ? 'hash;' : 'bad;'; }"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "ok;" + "inv;" * 8 + "ovf;max;cur;key;op;rel;relok;ref;refok;uid;"
            "adm;nocredit;norefund;own;ownhold;other;anon;captype;roletype;"
            "credit;debit;hold;release;refund;delta;exact;ins;bovf;neg;hash;hash;hash;",
            r.stderr,
        )

    def test_schema_holds_audit_unique(self):
        for s in ["SCHEMA_VERSION = 1", "MAX_CENTS = 1000000000000000",
                  "chilly_wallet_holds", "chilly_wallet_audit",
                  "UNIQUE KEY hold_journal_id (hold_journal_id)",
                  "amount_cents BIGINT NOT NULL", "state VARCHAR(16) NOT NULL",
                  "reference_journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0",
                  "chilly_wallet_schema_version", "dbDelta"]:
            self.assertIn(s, PLUGIN + CORE)
        self.assertNotRegex(CORE, r"(?i)\b(FLOAT|DOUBLE|DECIMAL)\s*\(")
        # Journal kinds and accounts extended for hold/release.
        for s in ["'hold'", "'release'", "'wallet:hold'"]:
            self.assertIn(s, LEDGER)

    def test_atomic_lock_conditional_and_idempotency_order(self):
        apply = PLUGIN.split("function chilly_wallet_service_apply(")[1].split(
            "function chilly_wallet_service_apply_current_user")[0]
        self.assertIn("chilly_catalogue_host_ok()", apply)
        self.assertIn("START TRANSACTION", apply)
        # Wallet row locked before duplicate check and balance guard,
        # so racing operations on one wallet serialise.
        self.assertLess(apply.index("FOR UPDATE"), apply.index("idempotency_key = %s"))
        self.assertLess(apply.index("idempotency_key = %s"),
                        apply.index("balance_cents = balance_cents"))
        for s in ["balance_cents >= %d", "balance_cents <= %d",
                  "INSERT IGNORE INTO $journals", "hash_equals",
                  "chilly_wallet_service_duplicate", "'mismatch'", "'insufficient'",
                  "ROLLBACK", "COMMIT"]:
            self.assertIn(s, apply)
        # Release state moves once, conditionally.
        self.assertIn("state = 'released'", apply)
        self.assertIn("AND state = 'held'", apply)
        # Refund bounded by the referenced debit, cumulatively.
        self.assertIn("operation = 'refund' AND state = 'applied'", apply)

    def test_audit_and_mirror_in_same_transaction(self):
        apply = PLUGIN.split("function chilly_wallet_service_apply(")[1].split(
            "function chilly_wallet_service_apply_current_user")[0]
        # Applied path: journal legs, old-ledger mirror and audit all
        # sit between the journal insert and COMMIT.
        tail = apply.split("INSERT IGNORE INTO $journals")[1]
        for s in ["INSERT INTO $legs_table", "'wallet_' . $operation",
                  "chilly_wallet_service_audit"]:
            self.assertIn(s, tail.split("COMMIT")[0])
        # Audit is append-only: no update or delete path.
        self.assertNotRegex(PLUGIN, r"(?i)(UPDATE|DELETE FROM)\s+\$audit")
        self.assertNotRegex(PLUGIN, r"(?i)(UPDATE|DELETE FROM)[^;]*chilly_wallet_audit")

    def test_boundary_actor_from_current_user_no_public_trigger(self):
        boundary = PLUGIN.split(
            "function chilly_wallet_service_apply_current_user")[1].split(
            "function chilly_wallet_service_proof")[0]
        self.assertIn("wp_get_current_user()", boundary)
        self.assertIn("current_user_can( 'manage_options' )", boundary)
        self.assertNotIn("register_rest_route", PLUGIN)
        self.assertNotIn("wp_ajax_nopriv", PLUGIN)
        self.assertNotIn("admin_post_chilly_wallet", PLUGIN)
        # No supplier or payment-rail call in the new core.
        self.assertNotRegex(CORE, r"(?i)supplier_|payram|wp_remote|curl_")

    def test_proof_fixtures_and_smoke(self):
        for s in ["story156-proof-credit", "story156-proof-hold",
                  "story156-proof-insufficient", "story156-proof-release",
                  "story156-proof-refund", "story156-proof-float",
                  "'amount_cents' => 10.5", "'amount_cents' => '100'",
                  "'amount_cents' => true", "story156-proof-overflow",
                  "innodb_lock_wait_timeout = 2", "story156-proof-race",
                  "'forbidden'  => $forbidden", "'invalid'    => $invalid",
                  "data-wallet-service-proof"]:
            self.assertIn(s, PLUGIN)
        for s in ["data-wallet-service-proof", "walletServiceProof",
                  'wallet.applied !== "6"', 'wallet.forbidden !== "3"',
                  'wallet.invalid !== "5"', 'wallet.overflow !== "2"',
                  'wallet.balance !== "0"', 'wallet.race !== "1"']:
            self.assertIn(s, SMOKE + PLUGIN)

    def test_story_contract(self):
        for s in ["Story 156", "dry-run ON", "live parked",
                  "Ask Check Decide Save Pick", "nothing double counts",
                  "No real payment"]:
            self.assertIn(s, STORY)


if __name__ == "__main__":
    unittest.main()
