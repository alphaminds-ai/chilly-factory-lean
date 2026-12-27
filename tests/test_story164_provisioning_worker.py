import pathlib, shutil, subprocess, unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
CORE_PATH = ROOT / "wp-content/plugins/example-hello-v2/src/ProvisioningWorker.php"
CORE = CORE_PATH.read_text() if CORE_PATH.exists() else ""
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
STORY = (ROOT / "stories/STORY-164-provisioning-worker.md").read_text()
PHP = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")


def php(code):
    return subprocess.run([PHP, "-r", code], capture_output=True, text=True, cwd=ROOT)


class T(unittest.TestCase):
    def test_pure_fixtures_validation_matrix_and_states(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/ProvisioningWorker.php';"
            "use ChillyLean\\ProvisioningWorker as W;"
            # Request validation: real positive ints, scenario allowlist.
            "echo W::validateRequest(9, 7, 'success')->isOk() ? 'ok;' : 'bad;';"
            "foreach ([9.0, '9', true, 0, -1, null] as $bad) {"
            "  echo !W::validateRequest($bad, 7, 'success')->isOk() ? 'binv;' : 'bad;'; }"
            "foreach ([7.0, '7', false, 0, -2, null] as $bad) {"
            "  echo !W::validateRequest(9, $bad, 'success')->isOk() ? 'winv;' : 'bad;'; }"
            "foreach (['live', 'SUCCESS', '', null, 1, ['success']] as $bad) {"
            "  echo !W::validateRequest(9, 7, $bad)->isOk() ? 'sinv;' : 'bad;'; }"
            "foreach (['success', 'timeout', 'malformed'] as $s) {"
            "  echo W::validateRequest(9, 7, $s)->isOk() ? 'scen;' : 'bad;'; }"
            # Authorisation: owner or admin, never another user.
            "echo W::authorize(7, ['chilly_reseller'], false, 7) ? 'own;' : 'bad;';"
            "echo W::authorize(7, ['customer'], false, 7) ? 'cust;' : 'bad;';"
            "echo W::authorize(1, ['administrator'], true, 7) ? 'adm;' : 'bad;';"
            "echo !W::authorize(8, ['chilly_reseller'], false, 7) ? 'other;' : 'bad;';"
            "echo !W::authorize(0, [], false, 7) ? 'anon;' : 'bad;';"
            "echo !W::authorize(1, ['administrator'], 'yes', 7) ? 'captype;' : 'bad;';"
            "echo !W::authorize(7, 'chilly_reseller', false, 7) ? 'roletype;' : 'bad;';"
            # One idempotency key per booking, hash binds wallet.
            "echo ('provisioning-booking-9' === W::idempotencyKey(9)) ? 'key;' : 'bad;';"
            "echo W::idempotencyKey(9) !== W::idempotencyKey(10) ? 'key2;' : 'bad;';"
            "echo W::payloadHash(9, 7) !== W::payloadHash(9, 8) ? 'hash;' : 'bad;';"
            "echo W::payloadHash(9, 7) !== W::payloadHash(10, 7) ? 'hash2;' : 'bad;';"
            # Booking eligibility: reserved/captured only.
            "echo W::bookingEligible('reserved') ? 'res;' : 'bad;';"
            "echo W::bookingEligible('captured') ? 'cap;' : 'bad;';"
            "foreach (['released', 'cancelled', 'failed', ''] as $s) {"
            "  echo !W::bookingEligible($s) ? 'refuse;' : 'bad;'; }"
            "echo ('booking_released' === W::bookingRefusalReason('released')) ? 'rrel;' : 'bad;';"
            "echo ('booking_cancelled' === W::bookingRefusalReason('cancelled')) ? 'rcan;' : 'bad;';"
            # State machine: only legal transitions.
            "echo W::transitionAllowed('pending', 'claimed') ? 'pclaim;' : 'bad;';"
            "echo W::transitionAllowed('retryable', 'claimed') ? 'rclaim;' : 'bad;';"
            "foreach (['claimed', 'succeeded', 'failed', 'retryable', 'dead-letter'] as $to) {"
            "  echo W::transitionAllowed('claimed', $to) ? 'ctrans;' : 'bad;'; }"
            "foreach (['succeeded', 'failed', 'dead-letter'] as $from) {"
            "  foreach (W::STATES as $to) {"
            "    echo !W::transitionAllowed($from, $to) ? 'term;' : 'bad;'; } }"
            "echo !W::transitionAllowed('pending', 'succeeded') ? 'pskip;' : 'bad;';"
            "echo !W::transitionAllowed('retryable', 'succeeded') ? 'rskip;' : 'bad;';"
            "echo !W::transitionAllowed('unknown', 'claimed') ? 'unk;' : 'bad;';"
            "foreach (['succeeded', 'failed', 'dead-letter'] as $s) {"
            "  echo W::isTerminal($s) ? 'isterm;' : 'bad;'; }"
            "foreach (['pending', 'claimed', 'retryable'] as $s) {"
            "  echo !W::isTerminal($s) ? 'notterm;' : 'bad;'; }"
            # Lease expiry boundary for crash recovery.
            "echo !W::leaseExpired(1000, 1000 + W::LEASE_SECONDS - 1) ? 'leasehold;' : 'bad;';"
            "echo W::leaseExpired(1000, 1000 + W::LEASE_SECONDS) ? 'leaseexp;' : 'bad;';"
            "echo !W::leaseExpired(0, 999999999) ? 'leasenone;' : 'bad;';"
            # Bounded retries: timeout retryable, then dead-letter.
            "echo ('retryable' === W::stateAfterOutcome('timeout', 1)) ? 'retry1;' : 'bad;';"
            "echo ('retryable' === W::stateAfterOutcome('timeout', W::MAX_ATTEMPTS - 1)) ? 'retry2;' : 'bad;';"
            "echo ('dead-letter' === W::stateAfterOutcome('timeout', W::MAX_ATTEMPTS)) ? 'dead;' : 'bad;';"
            "echo ('dead-letter' === W::stateAfterOutcome('timeout', W::MAX_ATTEMPTS + 5)) ? 'dead2;' : 'bad;';"
            "echo ('failed' === W::stateAfterOutcome('malformed', 1)) ? 'malf;' : 'bad;';"
            "echo ('succeeded' === W::stateAfterOutcome('succeeded', W::MAX_ATTEMPTS)) ? 'succ;' : 'bad;';"
            "echo ('failed' === W::stateAfterOutcome('unknown', 1)) ? 'unkfail;' : 'bad;';"
            "echo ('retry_bound_exhausted' === W::reasonFor('timeout', 'dead-letter')) ? 'rdead;' : 'bad;';"
            "echo ('fixture_timeout' === W::reasonFor('timeout', 'retryable')) ? 'rtime;' : 'bad;';"
            "echo ('fixture_malformed' === W::reasonFor('malformed', 'failed')) ? 'rmalf;' : 'bad;';"
            "echo ('' === W::reasonFor('succeeded', 'succeeded')) ? 'rsucc;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "ok;" + "binv;" * 6 + "winv;" * 6 + "sinv;" * 6 + "scen;" * 3
            + "own;cust;adm;other;anon;captype;roletype;"
            "key;key2;hash;hash2;res;cap;" + "refuse;" * 4 + "rrel;rcan;"
            "pclaim;rclaim;" + "ctrans;" * 5 + "term;" * 18
            + "pskip;rskip;unk;" + "isterm;" * 3 + "notterm;" * 3
            + "leasehold;leaseexp;leasenone;"
            "retry1;retry2;dead;dead2;malf;succ;unkfail;"
            "rdead;rtime;rmalf;rsucc;",
            r.stderr,
        )

    def test_fixture_outcomes_and_redaction_every_view(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/ProvisioningWorker.php';"
            "use ChillyLean\\ProvisioningWorker as W;"
            # Fixture adapter outcomes through the allowlist.
            "$ok = W::interpretFixture(W::fixtureProvision('success', 9));"
            "echo ('succeeded' === $ok['outcome'] && 'fixture-ref-9' === $ok['reference']) ? 'fok;' : 'bad;';"
            "$to = W::interpretFixture(W::fixtureProvision('timeout', 9));"
            "echo ('timeout' === $to['outcome'] && '' === $to['reference']) ? 'ftime;' : 'bad;';"
            "$mf = W::interpretFixture(W::fixtureProvision('malformed', 9));"
            "echo ('malformed' === $mf['outcome'] && '' === $mf['reference']) ? 'fmalf;' : 'bad;';"
            # Adversarial payloads: renamed, nested, wrong types.
            "foreach ([null, 'ok', 1, [], ['status' => 'ok'],"
            "  ['status' => 'ok', 'reference' => ''],"
            "  ['status' => 'ok', 'reference' => 'syn-p9'],"
            "  ['status' => 'ok', 'reference' => 9],"
            "  ['status' => 'error', 'reference' => 'fixture-ref-9'],"
            "  ['error' => 'syn-p9'], ['error' => ['timeout']]] as $bad) {"
            "  $r = W::interpretFixture($bad);"
            "  echo ('malformed' === $r['outcome'] && '' === $r['reference']) ? 'adv;' : 'bad;'; }"
            # Secret, cost and activation markers never reach a view.
            "$payload = W::fixtureProvision('success', 9);"
            "$view = W::publicView(['state' => 'succeeded', 'attempt_state' => 'succeeded',"
            "  'booking_id' => 9, 'attempt_id' => 3, 'attempt_count' => 1,"
            "  'reference' => $ok['reference'], 'reason' => '',"
            "  'secretKey' => 'syn-p1', 'wholesaleCost' => 111,"
            "  'activationCode' => 'syn-p2', 'meta' => $payload['meta']]);"
            "$json = json_encode([$ok, $to, $mf, $view]);"
            "foreach (['syn-p1','syn-p2','syn-p3','syn-p4','syn-p5','syn-p6',"
            "  'secretKey','wholesaleCost','activationCode','activation_secret','cost'] as $needle) {"
            "  echo false === strpos($json, $needle) ? 'redacted;' : 'bad;'; }"
            "echo (['state','attempt_state','booking_id','attempt_id','attempt_count','reference','reason']"
            "  === array_keys($view)) ? 'viewkeys;' : 'bad;';"
            # A poisoned result cannot smuggle a reference or reason.
            "$poison = W::publicView(['state' => 'succeeded', 'reference' => 'syn-p1',"
            "  'reason' => 'syn-p2', 'booking_id' => '9']);"
            "echo ('' === $poison['reference'] && '' === $poison['reason']"
            "  && 0 === $poison['booking_id']) ? 'poison;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "fok;ftime;fmalf;" + "adv;" * 11 + "redacted;" * 11 + "viewkeys;poison;",
            r.stderr,
        )

    def test_schema_attempts_audit_unique(self):
        for s in ["SCHEMA_VERSION = 1", "MAX_ATTEMPTS = 3", "LEASE_SECONDS = 120",
                  "chilly_provisioning_attempts", "chilly_provisioning_audit",
                  "UNIQUE KEY booking_id (booking_id)",
                  "UNIQUE KEY idempotency_key (idempotency_key)",
                  "state VARCHAR(16) NOT NULL", "attempt_count BIGINT NOT NULL",
                  "reference VARCHAR(64) NOT NULL", "reason VARCHAR(32) NOT NULL",
                  "claimed_at DATETIME NULL", "chilly_provisioning_schema_version",
                  "dbDelta"]:
            self.assertIn(s, PLUGIN + CORE)
        # No money column exists to debit or store a cost in.
        self.assertNotRegex(CORE, r"(?i)\b(cents|FLOAT|DOUBLE|DECIMAL)\b")

    def test_claim_exactly_once_lease_and_fencing(self):
        run = PLUGIN.split("function chilly_provisioning_worker_run(")[1].split(
            "function chilly_provisioning_worker_run_current_user")[0]
        self.assertIn("chilly_catalogue_host_ok()", run)
        self.assertIn("chilly_provisioning_worker_tx( 'START TRANSACTION' )", run)
        # Booking locked before attempt, claim before fixture call.
        self.assertLess(run.index("FROM $bookings WHERE id = %d FOR UPDATE"),
                        run.index("FROM $attempts WHERE booking_id = %d FOR UPDATE"))
        self.assertLess(run.index("FROM $attempts WHERE booking_id = %d FOR UPDATE"),
                        run.index("fixtureProvision"))
        self.assertLess(run.index("'claimed'"), run.index("fixtureProvision"))
        # Terminal and in-progress claims replay, never re-call.
        for s in ["isTerminal", "leaseExpired", "claim_in_progress",
                  "bookingEligible", "bookingRefusalReason",
                  "transitionAllowed", "MAX_ATTEMPTS",
                  "retry_bound_exhausted", "hash_equals",
                  "chilly_provisioning_worker_duplicate",
                  "chilly_provisioning_worker_reject",
                  "'wrong_owner'", "'refused'", "ROLLBACK", "COMMIT"]:
            self.assertIn(s, run)
        # Claim and completion are conditional on state and count.
        self.assertIn("WHERE id = %d AND state = %s AND attempt_count = %d", run)
        self.assertIn("WHERE id = %d AND state = 'claimed' AND attempt_count = %d", run)
        # Provisioning never writes wallet, journal or ledger.
        for s in ["chilly_wallets", "chilly_ledger", "INSERT INTO $journals",
                  "balance_cents = balance_cents"]:
            self.assertNotIn(s, run)

    def test_audit_append_only_and_no_public_trigger(self):
        boundary = PLUGIN.split(
            "function chilly_provisioning_worker_run_current_user")[1].split(
            "function chilly_provisioning_worker_proof")[0]
        self.assertIn("wp_get_current_user()", boundary)
        self.assertIn("current_user_can( 'manage_options' )", boundary)
        self.assertNotIn("register_rest_route", PLUGIN)
        self.assertNotIn("wp_ajax_nopriv", PLUGIN)
        self.assertNotIn("admin_post_chilly_provisioning", PLUGIN)
        # No live supplier or payment call in the new core.
        self.assertNotRegex(CORE, r"(?i)wp_remote|curl_|payram|ESIMACCESS_SECRET")
        # Audit is insert-only for the provisioning tables.
        self.assertNotRegex(PLUGIN, r"(?i)(UPDATE|DELETE FROM)\s+\$audit_table[^;]*provisioning")
        self.assertNotRegex(PLUGIN, r"(?i)(UPDATE|DELETE FROM)[^;]*chilly_provisioning_audit")

    def test_proof_fixtures_and_smoke(self):
        for s in ["story164-proof-credit", "story164-proof-stock",
                  "story164-proof-reserve-one", "story164-proof-capture-one",
                  "story164-proof-release-four", "story164-proof-race",
                  "innodb_lock_wait_timeout = 2",
                  "DATE_SUB(NOW(), INTERVAL 1 DAY)",
                  "state = 'cancelled'", "data-provisioning-worker-proof"]:
            self.assertIn(s, PLUGIN)
        for s in ["data-provisioning-worker-proof", "provisioningWorkerProof",
                  'worker.succeeded !== "3"', 'worker.duplicate !== "4"',
                  'worker.retryable !== "3"', 'worker.deadletter !== "1"',
                  'worker.failed !== "1"', 'worker.refused !== "2"',
                  'worker.forbidden !== "1"', 'worker.recovered !== "1"',
                  'worker.race !== "1"', 'worker.redacted !== "1"',
                  'worker.nodebit !== "1"']:
            self.assertIn(s, SMOKE + PLUGIN)

    def test_story_contract(self):
        for s in ["Story 164", "Issue 251", "dry-run", "test2 only", "live",
                  "Ask Check Decide Save Pick", "exactly once",
                  "No real supplier order", "2026-12-27 20:21 Asia/Dubai",
                  "Fixture proof is not live"]:
            self.assertIn(s, STORY)


if __name__ == "__main__":
    unittest.main()
