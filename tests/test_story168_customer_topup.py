import pathlib, re, shutil, subprocess, unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
CORE_PATH = ROOT / "wp-content/plugins/example-hello-v2/src/CustomerTopup.php"
CORE = CORE_PATH.read_text() if CORE_PATH.exists() else ""
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
STORY = (ROOT / "stories/STORY-168-customer-usage-topup.md").read_text()
PHP = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")
REQ = "require 'wp-content/plugins/example-hello-v2/src/CustomerTopup.php';use ChillyLean\\CustomerTopup as T;"


def php(code):
    return subprocess.run([PHP, "-r", REQ + code], capture_output=True, text=True, cwd=ROOT)


class T(unittest.TestCase):
    def test_authorize_matrix(self):
        code = (
            # Summary: administrator passes for any owner.
            "echo T::authorizeSummary(9, ['administrator'], true, 7) ? 'adm;' : 'bad;';"
            # Summary: the owner in an owner role passes.
            "foreach (['customer', 'chilly_reseller', 'chilly_affiliate', 'subscriber'] as $role) {"
            "  echo T::authorizeSummary(7, [$role], false, 7) ? 'owner;' : 'bad;'; }"
            # Summary: another customer, an editor owner, an
            # administrator without the capability and every
            # malformed actor are forbidden.
            "echo !T::authorizeSummary(8, ['customer'], false, 7) ? 'other;' : 'bad;';"
            "echo !T::authorizeSummary(7, ['editor'], false, 7) ? 'editor;' : 'bad;';"
            "echo !T::authorizeSummary(9, ['administrator'], false, 7) ? 'nocap;' : 'bad;';"
            "echo !T::authorizeSummary(9, ['administrator'], 'yes', 7) ? 'captype;' : 'bad;';"
            "echo !T::authorizeSummary(0, [], false, 7) ? 'anon;' : 'bad;';"
            "echo !T::authorizeSummary('7', ['customer'], false, 7) ? 'strid;' : 'bad;';"
            "echo !T::authorizeSummary(7, 'customer', false, 7) ? 'strroles;' : 'bad;';"
            "echo !T::authorizeSummary(7, [7], false, 7) ? 'introle;' : 'bad;';"
            "echo !T::authorizeSummary(null, null, null, null) ? 'nulls;' : 'bad;';"
            # Approve: administrator only, never the owner.
            "echo T::authorizeApprove(9, ['administrator'], true) ? 'appadm;' : 'bad;';"
            "echo !T::authorizeApprove(7, ['customer'], false) ? 'appowner;' : 'bad;';"
            "echo !T::authorizeApprove(9, ['administrator'], false) ? 'appnocap;' : 'bad;';"
            "echo !T::authorizeApprove(0, ['administrator'], true) ? 'appanon;' : 'bad;';"
            # Cancel: the owner in an owner role or an admin.
            "echo T::authorizeCancel(7, ['customer'], false, 7) ? 'canowner;' : 'bad;';"
            "echo T::authorizeCancel(9, ['administrator'], true, 7) ? 'canadm;' : 'bad;';"
            "echo !T::authorizeCancel(8, ['customer'], false, 7) ? 'canother;' : 'bad;';"
            "echo !T::authorizeCancel(7, ['editor'], false, 7) ? 'caneditor;' : 'bad;';"
            "echo !T::authorizeCancel(0, [], false, 7) ? 'cananon;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "adm;" + "owner;" * 4
            + "other;editor;nocap;captype;anon;strid;strroles;introle;nulls;"
            + "appadm;appowner;appnocap;appanon;"
            + "canowner;canadm;canother;caneditor;cananon;",
            r.stderr,
        )

    def test_validate_create(self):
        code = (
            "$v = T::validateCreate(7, 5000, 'USD', 'topup-key-1');"
            "echo $v->isOk() && 7 === $v->value()['wallet_user_id'] && 5000 === $v->value()['amount_cents'] ? 'ok;' : 'bad;';"
            "echo T::validateCreate(7, T::MAX_CENTS, 'USD', 'topup-key-1')->isOk() ? 'capok;' : 'bad;';"
            "echo 1000000 === T::MAX_CENTS ? 'cap;' : 'bad;';"
            "echo 7 === T::EXPIRY_DAYS ? 'expiry;' : 'bad;';"
            # Amount: zero, negative, over cap, float, string
            # and bool never pass.
            "foreach ([0, -5, T::MAX_CENTS + 1, 10.5, '5000', true, null] as $bad_amount) {"
            "  echo !T::validateCreate(7, $bad_amount, 'USD', 'topup-key-1')->isOk() ? 'amount;' : 'bad;'; }"
            # Owner: zero, negative, string and float never pass.
            "foreach ([0, -1, '7', 7.0, null] as $bad_owner) {"
            "  echo !T::validateCreate($bad_owner, 5000, 'USD', 'topup-key-1')->isOk() ? 'owner;' : 'bad;'; }"
            # Currency: USD only, exact case.
            "foreach (['EUR', 'usd', '', null, 0] as $bad_currency) {"
            "  echo !T::validateCreate(7, 5000, $bad_currency, 'topup-key-1')->isOk() ? 'currency;' : 'bad;'; }"
            # Key: the wallet service key shape.
            "foreach (['short', 'bad key!', '-leading-dash', '', null, 12345678] as $bad_key) {"
            "  echo !T::validateCreate(7, 5000, 'USD', $bad_key)->isOk() ? 'key;' : 'bad;'; }"
            "echo T::validateCreate(7, 5000, 'USD', 'a2345678')->isOk() ? 'keyok;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "ok;capok;cap;expiry;" + "amount;" * 7 + "owner;" * 5
            + "currency;" * 5 + "key;" * 6 + "keyok;",
            r.stderr,
        )

    def test_payload_hash_and_expiry(self):
        code = (
            "$h = T::payloadHash(7, 5000, 'USD');"
            "echo $h === T::payloadHash(7, 5000, 'USD') ? 'stable;' : 'bad;';"
            "echo 64 === strlen($h) && 1 === preg_match('/^[0-9a-f]{64}$/', $h) ? 'shape;' : 'bad;';"
            "echo $h === hash('sha256', 'topup|7|5000|USD') ? 'formula;' : 'bad;';"
            "echo $h !== T::payloadHash(8, 5000, 'USD') ? 'diffowner;' : 'bad;';"
            "echo $h !== T::payloadHash(7, 5001, 'USD') ? 'diffamount;' : 'bad;';"
            "echo $h !== T::payloadHash(7, 5000, 'EUR') ? 'diffcurrency;' : 'bad;';"
            # Expired when now reaches expires_at.
            "echo !T::isExpired('2027-01-08 00:00:00', '2027-01-07 23:59:59') ? 'before;' : 'bad;';"
            "echo T::isExpired('2027-01-08 00:00:00', '2027-01-08 00:00:00') ? 'at;' : 'bad;';"
            "echo T::isExpired('2020-01-01 00:00:00', '2026-12-31 00:00:00') ? 'after;' : 'bad;';"
            "echo !T::isExpired('not-a-date', '2026-12-31 00:00:00') ? 'malformed;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "stable;shape;formula;diffowner;diffamount;diffcurrency;before;at;after;malformed;",
            r.stderr,
        )

    def test_request_view_allowlist(self):
        code = (
            "$row = ['id' => 5, 'wallet_user_id' => 7, 'amount_cents' => 5000,"
            "  'currency' => 'USD', 'state' => 'pending', 'journal_id' => 42,"
            "  'idempotency_key' => 'topup-key-1', 'created_at' => '2026-12-31 01:00:00',"
            "  'updated_at' => '2026-12-31 01:05:00', 'expires_at' => '2027-01-07 01:00:00',"
            "  'payload_hash' => 'syn-p1', 'secretKey' => 'syn-p2', 'wholesaleCost' => 111,"
            "  'activationCode' => 'syn-p3', 'email' => 'leak@example.com'];"
            "$view = T::requestView($row);"
            "echo (['id','wallet_user_id','amount_cents','currency','state','journal_id','idempotency_key','created_at','updated_at','expires_at']"
            "  === array_keys($view)) ? 'keys;' : 'bad;';"
            "$json = json_encode($view);"
            "foreach (['syn-p1', 'syn-p2', 'syn-p3', 'payload_hash', 'secretKey', 'wholesaleCost',"
            "  'activationCode', 'email', 'leak@example.com'] as $needle) {"
            "  echo false === strpos($json, $needle) ? 'redacted;' : 'bad;'; }"
            "echo 5 === $view['id'] && 7 === $view['wallet_user_id'] && 5000 === $view['amount_cents']"
            "  && 'pending' === $view['state'] && 42 === $view['journal_id'] ? 'vals;' : 'bad;';"
            # Every known state passes; an unknown state is dropped.
            "foreach (['pending', 'approving', 'approved', 'cancelled', 'expired'] as $state) {"
            "  echo $state === T::requestView(['state' => $state])['state'] ? 'state;' : 'bad;'; }"
            "echo '' === T::requestView(['state' => 'syn-p4'])['state'] ? 'unknown;' : 'bad;';"
            # Poisoned scalars and timestamps fail closed.
            "$poison = T::requestView(['id' => '5', 'wallet_user_id' => -1, 'amount_cents' => '5000',"
            "  'currency' => 'EUR', 'journal_id' => -2, 'idempotency_key' => 9,"
            "  'created_at' => 'yesterday', 'updated_at' => 123, 'expires_at' => null]);"
            "echo 0 === $poison['id'] && 0 === $poison['wallet_user_id'] && 0 === $poison['amount_cents']"
            "  && '' === $poison['currency'] && 0 === $poison['journal_id'] && '' === $poison['idempotency_key']"
            "  && '' === $poison['created_at'] && '' === $poison['expires_at'] ? 'poison;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "keys;" + "redacted;" * 9 + "vals;" + "state;" * 5 + "unknown;poison;",
            r.stderr,
        )

    def test_create_and_drop_sql_guards(self):
        code = (
            "$sql = T::createSql('wp_chilly_topup_requests', 'wp_chilly_topup_audit', '');"
            "echo 2 === count($sql) ? 'two;' : 'bad;';"
            "echo [] === T::createSql('bad-name', 'wp_chilly_topup_audit', '') ? 'badreq;' : 'bad;';"
            "echo [] === T::createSql('wp_chilly_topup_requests', 'bad;name', '') ? 'badaudit;' : 'bad;';"
            "echo [] === T::createSql('', '', '') ? 'empty;' : 'bad;';"
            "$drop = T::dropSql('wp_chilly_topup_requests', 'wp_chilly_topup_audit');"
            # Downgrade drops the audit table first.
            "echo 'DROP TABLE IF EXISTS wp_chilly_topup_audit' === $drop[0]"
            "  && 'DROP TABLE IF EXISTS wp_chilly_topup_requests' === $drop[1] ? 'droporder;' : 'bad;';"
            "echo [] === T::dropSql('bad-name', 'wp_chilly_topup_audit') ? 'dropbad;' : 'bad;';"
            "echo [] === T::dropSql('wp_chilly_topup_requests', '') ? 'dropempty;' : 'bad;';"
            "echo 1 === T::SCHEMA_VERSION ? 'schema;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "two;badreq;badaudit;empty;droporder;dropbad;dropempty;schema;",
            r.stderr,
        )
        for s in ["wallet_user_id", "amount_cents BIGINT", "currency CHAR(3)",
                  "state VARCHAR(16) NOT NULL DEFAULT 'pending'",
                  "idempotency_key VARCHAR(128) NOT NULL", "payload_hash CHAR(64)",
                  "journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0", "expires_at DATETIME",
                  "KEY wallet_state (wallet_user_id, state)",
                  "UNIQUE KEY idempotency_key (idempotency_key)",
                  "operation VARCHAR(16) NOT NULL", "request_id BIGINT UNSIGNED",
                  "KEY wallet_created (wallet_user_id, id)"]:
            self.assertIn(s, CORE)

    def test_wp_layer_functions_and_credit_call(self):
        for name in ["chilly_topup_tables", "chilly_topup_migrate", "chilly_topup_audit",
                     "chilly_topup_summary", "chilly_topup_create", "chilly_topup_cancel",
                     "chilly_topup_approve", "chilly_topup_summary_current_user",
                     "chilly_topup_create_current_user", "chilly_topup_cancel_current_user",
                     "chilly_topup_approve_current_user", "chilly_topup_proof",
                     "chilly_topup_proof_run", "chilly_topup_marker"]:
            self.assertIn(f"function {name}(", PLUGIN)
        for s in ["chilly_topup_requests", "chilly_topup_audit",
                  "chilly_topup_schema_version", "chilly_topup_proof_v1",
                  "CustomerTopup::validateCreate(", "CustomerTopup::authorizeSummary(",
                  "CustomerTopup::authorizeCancel(", "CustomerTopup::authorizeApprove(",
                  "CustomerTopup::payloadHash(", "CustomerTopup::isExpired(",
                  "CustomerTopup::createSql(", "CustomerTopup::dropSql(",
                  "data-topup-proof", "999060", "999061", "999062"]:
            self.assertIn(s, PLUGIN)
        # Approval credits through the wallet service under
        # the deterministic per-request key, and only there.
        approve = PLUGIN.split("function chilly_topup_approve(")[1].split(
            "function chilly_topup_summary_current_user")[0]
        self.assertIn("chilly_wallet_service_apply(", approve)
        self.assertIn("'story168-topup-' . $request_id", approve)
        self.assertIn("'operation'            => 'credit'", approve)
        # Create credits nothing: no wallet call in create.
        create = PLUGIN.split("function chilly_topup_create(")[1].split(
            "function chilly_topup_cancel(")[0]
        self.assertNotIn("chilly_wallet_service_apply(", create)
        # Summary reads the contracted sources only.
        summary = PLUGIN.split("function chilly_topup_summary(")[1].split(
            "function chilly_topup_create(")[0]
        self.assertIn("chilly_topup_balance( $owner_id )", summary)
        balance_helper = PLUGIN.split("function chilly_topup_balance(")[1].split(
            "function chilly_topup_summary(")[0]
        self.assertIn("chilly_wallets", balance_helper)
        self.assertIn("state = 'held'", summary)
        self.assertIn("state = 'captured'", summary)
        # Current-user wrappers take the actor from WordPress.
        wrappers = PLUGIN.split("function chilly_topup_summary_current_user(")[1].split(
            "function chilly_topup_proof(")[0]
        self.assertEqual(wrappers.count("wp_get_current_user()"), 4)
        self.assertEqual(wrappers.count("current_user_can( 'manage_options' )"), 4)

    def test_no_public_surface_for_topup(self):
        layer = PLUGIN.split("function chilly_topup_tables(")[1].split(
            "function chilly_topup_marker(")[0]
        self.assertNotIn("register_rest_route", layer)
        self.assertNotIn("wp_ajax", layer)
        self.assertNotIn("admin_post_", layer)
        self.assertNotIn("<form", layer)
        self.assertNotIn("<button", layer)
        self.assertNotIn("wp_remote", layer)

    def test_proof_is_failure_safe_and_retryable(self):
        wrapper = PLUGIN.split("function chilly_topup_proof(")[1].split(
            "function chilly_topup_proof_run(")[0]
        self.assertIn("catch ( \\Throwable $error )", wrapper)
        self.assertIn("chilly_topup_proof_run()", wrapper)
        self.assertIn("$recorded['complete'] ?? 0", wrapper)
        self.assertIn("'complete'         => 0", wrapper)
        self.assertIn("'diagnostics'", wrapper)
        self.assertIn("$error->getMessage()", wrapper)
        body = PLUGIN.split("function chilly_topup_proof_run(")[1].split(
            "add_action( 'plugins_loaded', 'chilly_topup_proof'")[0]
        self.assertIn("'complete'          => 1", body)
        self.assertIn("$record['complete']    = 0", body)
        self.assertIn("'check failed: '", body)
        self.assertIn("$failed_checks", body)
        for s in ["story168-proof-seed-credit", "story168-proof-seed-hold",
                  "story168-proof-booking-",
                  "story168-proof-topup-1", "story168-proof-topup-2",
                  "story168-proof-topup-expired", "16 === $audit_delta"]:
            self.assertIn(s, body)

    def test_proof_fixtures_and_smoke(self):
        for s in ["data-topup-proof", "topupProof",
                  'topup.complete !== "1"', 'topup.summary !== "1"',
                  'topup.balance !== "8000"', 'topup.held !== "2000"',
                  'topup.capturedCount !== "2"', 'topup.capturedCents !== "4500"',
                  'topup.created !== "1"', 'topup.duplicate !== "1"',
                  'topup.mismatch !== "1"', 'topup.invalid !== "4"',
                  'topup.forbidden !== "4"', 'topup.approvedBalance !== "13000"',
                  'topup.approveDuplicate !== "1"', 'topup.cancelled !== "1"',
                  'topup.refused !== "2"', 'topup.expired !== "1"',
                  'topup.redacted !== "1"', 'topup.audit !== "16"',
                  'topup.migration !== "1"', 'topup.downgrade !== "1"',
                  'topup.schema !== "1"', 'topup.dryRun !== "1"']:
            self.assertIn(s, SMOKE + PLUGIN)

    def test_wp_layer_proof_and_direct_sequence_execute_under_stubs(self):
        harness = ROOT / "tests/run-story168-wp-layer.php"
        self.assertTrue(harness.exists())
        harness_text = harness.read_text()
        for s in ["chilly_failed_queue_proof_v1", "story168 wp-layer"]:
            self.assertIn(s, harness_text)
        r = subprocess.run([PHP, str(harness)], capture_output=True, text=True, cwd=ROOT)
        self.assertEqual(r.returncode, 0, (r.stdout + r.stderr)[-3000:])
        self.assertIn("story168 wp-layer PASS", r.stdout)
        self.assertNotIn("Fatal error", r.stderr)

    def test_story_contract(self):
        for s in ["Story 168", "Issue 265", "dry-run", "test2 only", "live",
                  "Ask Check Decide Save Pick", "Story ask:",
                  "- ASK:", "- CHECK:", "- DECIDE:", "- SAVE:", "- PICK:",
                  "policy/gates.json", "administrator only",
                  "no truthy", "Fixture proof is not live"]:
            self.assertIn(s, STORY)


if __name__ == "__main__":
    unittest.main()
