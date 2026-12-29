import pathlib, re, shutil, subprocess, unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
CORE_PATH = ROOT / "wp-content/plugins/example-hello-v2/src/AdminFailedQueue.php"
CORE = CORE_PATH.read_text() if CORE_PATH.exists() else ""
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
STORY = (ROOT / "stories/STORY-167-admin-failed-work-queue.md").read_text()
PHP = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")
REQ = "require 'wp-content/plugins/example-hello-v2/src/AdminFailedQueue.php';use ChillyLean\\AdminFailedQueue as Q;"


def php(code):
    return subprocess.run([PHP, "-r", REQ + code], capture_output=True, text=True, cwd=ROOT)


class T(unittest.TestCase):
    def test_authorize_admin_only(self):
        code = (
            # Administrator with manage_options exactly true passes.
            "echo Q::authorize(1, ['administrator'], true) ? 'adm;' : 'bad;';"
            "echo Q::authorize(7, ['editor', 'administrator'], true) ? 'adm2;' : 'bad;';"
            # Every non-admin role is forbidden, including the
            # owner of the rows and a customer.
            "foreach ([['chilly_reseller'], ['customer'], ['subscriber'], ['editor'], ['shop_manager'], []] as $roles) {"
            "  echo !Q::authorize(7, $roles, false) ? 'forbid;' : 'bad;'; }"
            # An administrator role without the capability, or
            # with a non-boolean capability, is forbidden.
            "echo !Q::authorize(1, ['administrator'], false) ? 'nocap;' : 'bad;';"
            "echo !Q::authorize(1, ['administrator'], 'yes') ? 'captype;' : 'bad;';"
            "echo !Q::authorize(1, ['administrator'], 1) ? 'capint;' : 'bad;';"
            # Anonymous and malformed actors are forbidden.
            "echo !Q::authorize(0, [], false) ? 'anon;' : 'bad;';"
            "echo !Q::authorize(0, ['administrator'], true) ? 'anonadm;' : 'bad;';"
            "echo !Q::authorize(-1, ['administrator'], true) ? 'neg;' : 'bad;';"
            "echo !Q::authorize('1', ['administrator'], true) ? 'strid;' : 'bad;';"
            "echo !Q::authorize(1, 'administrator', true) ? 'strroles;' : 'bad;';"
            "echo !Q::authorize(1, null, true) ? 'nullroles;' : 'bad;';"
            "echo !Q::authorize(null, null, null) ? 'nulls;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "adm;adm2;" + "forbid;" * 6
            + "nocap;captype;capint;anon;anonadm;neg;strid;strroles;nullroles;nulls;",
            r.stderr,
        )

    def test_filter_validation_and_clamping(self):
        code = (
            "$v = Q::validateFilters('', '', 1, 20);"
            "echo $v->isOk() ? 'all;' : 'bad;';"
            "$v = Q::validateFilters('provisioning', 'dead-letter', 2, 10);"
            "echo $v->isOk() && 'provisioning' === $v->value()['type'] ? 'typed;' : 'bad;';"
            "foreach (['refund-cancel-revoke', 'reconciliation'] as $t) {"
            "  echo Q::validateFilters($t, '', 1, 20)->isOk() ? 'type;' : 'bad;'; }"
            "foreach (['failed', 'retryable', 'refused'] as $s) {"
            "  echo Q::validateFilters('', $s, 1, 20)->isOk() ? 'status;' : 'bad;'; }"
            # Unknown types and statuses are refused, never widened.
            "foreach (['orders', 'Provisioning', 'syn-p1', ' provisioning'] as $bad) {"
            "  echo !Q::validateFilters($bad, '', 1, 20)->isOk() ? 'tinv;' : 'bad;'; }"
            "foreach (['succeeded', 'applied', 'claimed', 'pending', 'syn-p2'] as $bad) {"
            "  echo !Q::validateFilters('', $bad, 1, 20)->isOk() ? 'sinv;' : 'bad;'; }"
            "echo !Q::validateFilters(null, '', 1, 20)->isOk() ? 'tnull;' : 'bad;';"
            "echo !Q::validateFilters('', null, 1, 20)->isOk() ? 'snull;' : 'bad;';"
            # Non-integer page and page size are refused.
            "foreach (['1', 1.5, null, true] as $bad) {"
            "  echo !Q::validateFilters('', '', $bad, 20)->isOk() ? 'pinv;' : 'bad;';"
            "  echo !Q::validateFilters('', '', 1, $bad)->isOk() ? 'ppinv;' : 'bad;'; }"
            # Bounds are clamped: page at least one, page size
            # one to the stated cap of 50.
            "echo 50 === Q::MAX_PER_PAGE ? 'cap;' : 'bad;';"
            "echo 20 === Q::DEFAULT_PER_PAGE ? 'def;' : 'bad;';"
            "$v = Q::validateFilters('', '', 0, 0)->value();"
            "echo 1 === $v['page'] && 1 === $v['per_page'] ? 'low;' : 'bad;';"
            "$v = Q::validateFilters('', '', -9, 9999)->value();"
            "echo 1 === $v['page'] && 50 === $v['per_page'] ? 'high;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "all;typed;" + "type;" * 2 + "status;" * 3 + "tinv;" * 4 + "sinv;" * 5
            + "tnull;snull;" + "pinv;ppinv;" * 4 + "cap;def;low;high;",
            r.stderr,
        )

    def test_reason_vocabulary_is_fixed(self):
        code = (
            # Stored codes in the vocabulary pass through.
            "echo 'fixture_timeout' === Q::reasonFor('provisioning', 'fixture_timeout', 'retryable') ? 'vocab;' : 'bad;';"
            "echo 'retry_bound_exhausted' === Q::reasonFor('provisioning', 'retry_bound_exhausted', 'dead-letter') ? 'vocab2;' : 'bad;';"
            "echo 'already_cancelled' === Q::reasonFor('refund-cancel-revoke', 'already_cancelled', 'refused') ? 'vocab3;' : 'bad;';"
            "echo 'booking_not_captured' === Q::reasonFor('refund-cancel-revoke', 'booking_not_captured', 'refused') ? 'vocab4;' : 'bad;';"
            # Free text from a stored row is never echoed: it is
            # replaced by the fixed generic code for type/state.
            "echo 'provisioning_failed' === Q::reasonFor('provisioning', 'syn-p1-free-text', 'failed') ? 'gen;' : 'bad;';"
            "echo 'retry_bound_exhausted' === Q::reasonFor('provisioning', 'supplier said no', 'dead-letter') ? 'gen2;' : 'bad;';"
            "echo 'provisioning_failed' === Q::reasonFor('provisioning', '', 'retryable') ? 'gen3;' : 'bad;';"
            "echo 'action_refused' === Q::reasonFor('refund-cancel-revoke', 'leak@example.com', 'refused') ? 'gen4;' : 'bad;';"
            "echo 'action_failed' === Q::reasonFor('refund-cancel-revoke', 'anything at all', 'failed') ? 'gen5;' : 'bad;';"
            # Every code the core can emit is in the fixed
            # vocabulary and in the fixed code shape.
            "$ok = true;"
            "foreach (Q::REASONS as $reason) {"
            "  $ok = $ok && 1 === preg_match('/^[a-z_]{1,32}$/', $reason); }"
            "echo $ok ? 'shape;' : 'bad;';"
            "echo count(Q::REASONS) === count(array_unique(Q::REASONS)) ? 'uniq;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "vocab;vocab2;vocab3;vocab4;gen;gen2;gen3;gen4;gen5;shape;uniq;",
            r.stderr,
        )

    def test_item_view_allowlist_and_poison(self):
        code = (
            "$row = ['id' => 5, 'booking_id' => 9101, 'owner_id' => 7,"
            "  'state' => 'failed', 'reason' => 'fixture_malformed', 'attempt_count' => 2,"
            "  'created_at' => '2026-12-29 01:00:00', 'updated_at' => '2026-12-29 01:05:00',"
            "  'secretKey' => 'syn-p1', 'wholesaleCost' => 111, 'activationCode' => 'syn-p2',"
            "  'payload' => 'syn-p3', 'email' => 'leak@example.com', 'reference' => 'fixture-ref-9'];"
            "$view = Q::itemView($row, 'provisioning');"
            "echo (['id','type','status','reason','booking_id','owner_id','attempt_count','created_at','updated_at']"
            "  === array_keys($view)) ? 'keys;' : 'bad;';"
            "$json = json_encode($view);"
            "foreach (['syn-p1', 'syn-p2', 'syn-p3', 'secretKey', 'wholesaleCost', 'activationCode',"
            "  'payload', 'email', 'leak@example.com', 'reference', 'fixture-ref-9'] as $needle) {"
            "  echo false === strpos($json, $needle) ? 'redacted;' : 'bad;'; }"
            "echo 5 === $view['id'] && 9101 === $view['booking_id'] && 7 === $view['owner_id']"
            "  && 2 === $view['attempt_count'] && 'failed' === $view['status'] ? 'vals;' : 'bad;';"
            # Refund records have no attempt count: null, not invented.
            "$refund = Q::itemView(['id' => 9, 'booking_id' => 9201, 'owner_id' => 7,"
            "  'state' => 'refused', 'reason' => 'already_cancelled', 'attempt_count' => null,"
            "  'created_at' => '2026-12-29 01:30:00', 'updated_at' => '2026-12-29 01:30:00'], 'refund-cancel-revoke');"
            "echo null === $refund['attempt_count'] && 'refused' === $refund['status'] ? 'refund;' : 'bad;';"
            # Poisoned rows fail closed: a state outside the
            # source vocabulary or a non-positive id yields an
            # item the queue drops, and bad timestamps clear.
            "$poison = Q::itemView(['id' => '5', 'booking_id' => -1, 'owner_id' => '7',"
            "  'state' => 'syn-p4', 'reason' => 'syn-p5', 'attempt_count' => '2',"
            "  'created_at' => 'yesterday', 'updated_at' => 123], 'provisioning');"
            "echo 0 === $poison['id'] && '' === $poison['status'] && '' === $poison['created_at']"
            "  && null === $poison['attempt_count'] && 'provisioning_failed' === $poison['reason'] ? 'poison;' : 'bad;';"
            # A provisioning state is not valid for a refund row.
            "$cross = Q::itemView(['id' => 3, 'state' => 'dead-letter'], 'refund-cancel-revoke');"
            "echo '' === $cross['status'] ? 'cross;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "keys;" + "redacted;" * 11 + "vals;refund;poison;cross;",
            r.stderr,
        )

    def _items(self):
        return (
            "$mk = static function (int $id, string $type, string $status, string $created): array {"
            "  return Q::itemView(['id' => $id, 'booking_id' => 9000 + $id, 'owner_id' => 7,"
            "    'state' => $status, 'reason' => '', 'attempt_count' => null,"
            "    'created_at' => $created, 'updated_at' => $created], $type); };"
            "$items = ["
            "  $mk(1, 'provisioning', 'failed', '2026-12-29 01:00:00'),"
            "  $mk(2, 'provisioning', 'dead-letter', '2026-12-29 02:00:00'),"
            "  $mk(3, 'provisioning', 'retryable', '2026-12-29 03:00:00'),"
            "  $mk(4, 'refund-cancel-revoke', 'refused', '2026-12-29 01:30:00'),"
            "  $mk(5, 'refund-cancel-revoke', 'refused', '2026-12-29 02:30:00'),"
            "  $mk(6, 'provisioning', 'failed', '2026-12-29 05:00:00'),"
            "  $mk(7, 'refund-cancel-revoke', 'refused', '2026-12-29 02:30:00'),"
            "];"
        )

    def test_queue_page_filter_order_pagination(self):
        code = (
            self._items()
            + "$f = static fn(string $t, string $s, int $p, int $pp): array =>"
            "  Q::validateFilters($t, $s, $p, $pp)->value();"
            # Unfiltered: all rows, newest first, stable
            # tiebreak by larger id (7 before 5 at 02:30).
            "$page = Q::queuePage($items, $f('', '', 1, 20));"
            "echo 7 === $page['total'] && [6, 3, 7, 5, 2, 4, 1] === array_column($page['items'], 'id') ? 'order;' : 'bad;';"
            # Type filter cannot leak the other type.
            "$page = Q::queuePage($items, $f('provisioning', '', 1, 20));"
            "echo 4 === $page['total'] && [6, 3, 2, 1] === array_column($page['items'], 'id') ? 'prov;' : 'bad;';"
            "$page = Q::queuePage($items, $f('refund-cancel-revoke', '', 1, 20));"
            "echo 3 === $page['total'] && [7, 5, 4] === array_column($page['items'], 'id') ? 'refund;' : 'bad;';"
            # Status filter cannot leak another status, and a
            # combined filter cannot leak outside either.
            "$page = Q::queuePage($items, $f('', 'failed', 1, 20));"
            "echo 2 === $page['total'] && [6, 1] === array_column($page['items'], 'id') ? 'failed;' : 'bad;';"
            "$page = Q::queuePage($items, $f('provisioning', 'refused', 1, 20));"
            "echo 0 === $page['total'] && [] === $page['items'] ? 'combo;' : 'bad;';"
            "$page = Q::queuePage($items, $f('refund-cancel-revoke', 'refused', 1, 20));"
            "echo 3 === $page['total'] ? 'combo2;' : 'bad;';"
            # Reconciliation contributes no items, ever.
            "$page = Q::queuePage($items, $f('reconciliation', '', 1, 20));"
            "echo 0 === $page['total'] && [] === $page['items'] && 1 === $page['total_pages'] ? 'recon;' : 'bad;';"
            # Pagination slices in order and clamps the page
            # to the real page count at both ends.
            "$page = Q::queuePage($items, $f('', '', 2, 2));"
            "echo 4 === $page['total_pages'] && [7, 5] === array_column($page['items'], 'id') ? 'page2;' : 'bad;';"
            "$page = Q::queuePage($items, $f('', '', 99, 2));"
            "echo 4 === $page['page'] && [1] === array_column($page['items'], 'id') ? 'clamp;' : 'bad;';"
            "$page = Q::queuePage($items, $f('', '', 1, 3));"
            "echo [6, 3, 7] === array_column($page['items'], 'id') ? 'page1of3;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "order;prov;refund;failed;combo;combo2;recon;page2;clamp;page1of3;",
            r.stderr,
        )

    def test_reconciliation_unavailable_and_schema(self):
        code = (
            "$r = Q::reconciliationStatus();"
            "echo false === $r['available'] && null === $r['count'] ? 'unavail;' : 'bad;';"
            "echo 1 === Q::SCHEMA_VERSION ? 'schema;' : 'bad;';"
        )
        r = php(code)
        self.assertEqual(r.stdout, "unavail;schema;", r.stderr)
        for s in ["chilly_failed_queue_audit", "actor_user_id BIGINT UNSIGNED NOT NULL",
                  "filter_type VARCHAR(32) NOT NULL", "filter_status VARCHAR(16) NOT NULL",
                  "chilly_failed_queue_schema_version", "dbDelta"]:
            self.assertIn(s, PLUGIN + CORE)

    def test_wp_layer_reads_sources_and_writes_only_audit(self):
        view = PLUGIN.split("function chilly_failed_queue_view(")[1].split(
            "function chilly_failed_queue_view_current_user")[0]
        # Reads both source tables, in the contracted states only.
        self.assertIn("FROM $attempts WHERE state IN ('failed', 'dead-letter', 'retryable')", view)
        self.assertIn("FROM $actions WHERE state IN ('refused', 'failed')", view)
        self.assertIn("AdminFailedQueue::authorize(", view)
        self.assertIn("AdminFailedQueue::validateFilters(", view)
        self.assertIn("AdminFailedQueue::itemView(", view)
        self.assertIn("AdminFailedQueue::queuePage(", view)
        self.assertIn("chilly_failed_queue_audit(", view)
        # The view layer never writes to a source table and
        # never calls a money, provisioning or supplier path.
        layer = PLUGIN.split("function chilly_failed_queue_tables(")[1].split(
            "function chilly_failed_queue_proof(")[0]
        for s in ["INSERT INTO $attempts", "UPDATE $attempts", "DELETE FROM $attempts",
                  "INSERT INTO $actions", "UPDATE $actions", "DELETE FROM $actions",
                  "INSERT INTO $journals", "balance_cents = balance_cents",
                  "chilly_provisioning_worker_run(", "chilly_refund_cancel_apply(",
                  "wp_remote", "register_rest_route", "wp_ajax", "admin_post_chilly_failed_queue"]:
            self.assertNotIn(s, layer)
        # The audit insert is the only insert in the layer.
        self.assertEqual(layer.count("INSERT INTO"), 1)
        self.assertIn("INSERT INTO $audit_table (actor_user_id, filter_type, filter_status, page, per_page, total)", layer)
        # The current-user boundary takes the actor from
        # WordPress, never from request data.
        boundary = PLUGIN.split("function chilly_failed_queue_view_current_user(")[1].split(
            "function chilly_failed_queue_proof(")[0]
        self.assertIn("wp_get_current_user()", boundary)
        self.assertIn("current_user_can( 'manage_options' )", boundary)

    def test_no_action_surface_anywhere(self):
        # No retry or action endpoint was added by this story:
        # the plugin gains no new REST route, AJAX hook or
        # admin-post hook for the queue, and the core names no
        # action operation.
        self.assertNotIn("chilly_failed_queue_retry", PLUGIN + CORE)
        self.assertNotIn("failed_queue_requeue", PLUGIN + CORE)
        self.assertNotRegex(CORE, r"(?i)function\s+\w*(retry|requeue|refund|cancel|revoke)\w*\s*\(")
        proof_and_view = PLUGIN.split("function chilly_failed_queue_tables(")[1].split(
            "function chilly_failed_queue_marker(")[0]
        self.assertNotIn("register_rest_route", proof_and_view)
        self.assertNotIn("wp_ajax", proof_and_view)
        self.assertNotIn("admin_post_", proof_and_view)
        self.assertNotIn("<form", proof_and_view)
        self.assertNotIn("<button", proof_and_view)

    def test_proof_is_failure_safe_and_retryable(self):
        wrapper = PLUGIN.split("function chilly_failed_queue_proof(")[1].split(
            "function chilly_failed_queue_proof_run(")[0]
        # Guarded: any Throwable is caught inside the wrapper.
        self.assertIn("catch ( \\Throwable $error )", wrapper)
        self.assertIn("chilly_failed_queue_proof_run()", wrapper)
        # The skip check reads the complete flag, so a failed
        # record (complete = 0, with diagnostics) never blocks
        # a retry, and diagnostics are recorded on failure.
        self.assertIn("$recorded['complete'] ?? 0", wrapper)
        self.assertIn("'complete'       => 0", wrapper)
        self.assertIn("'diagnostics'", wrapper)
        self.assertIn("$error->getMessage()", wrapper)
        # Success is recorded only by the proof body, with
        # complete = 1, after every check held.
        body = PLUGIN.split("function chilly_failed_queue_proof_run(")[1].split(
            "add_action( 'plugins_loaded', 'chilly_failed_queue_proof'")[0]
        self.assertIn("'complete'       => 1", body)
        self.assertLess(body.index("1 !== $migration_ok || 1 !== $downgrade_ok"), body.index("'complete'       => 1"))
        # A check failure (not only a Throwable) also records
        # diagnostics: the proof body writes a complete = 0
        # record naming the failed checks before returning,
        # so the failed proof stays retryable with evidence.
        self.assertIn("'complete'       => 0", body)
        self.assertIn("'check failed: '", body)
        self.assertIn("$failed_checks", body)
        self.assertLess(body.index("'complete'       => 0"), body.index("'complete'       => 1"))
        # Counts are scoped to the seeded fixture booking ids,
        # never the global view totals: earlier stories' proofs
        # left queue rows in the same source tables.
        self.assertIn("$fixture_bookings", body)
        self.assertIn("array( 9101, 9102, 9103, 9105, 9201, 9202 )", body)
        self.assertIn("$total_scoped", body)
        self.assertNotIn("'total'          => $all['total']", body)
        for s in ["story167-proof-attempt-", "story167-proof-action-",
                  "data-failed-queue-proof", "999050"]:
            self.assertIn(s, PLUGIN)

    def test_proof_fixtures_and_smoke(self):
        for s in ["data-failed-queue-proof", "failedQueueProof",
                  'failedQueue.total !== "6"', 'failedQueue.provisioning !== "4"',
                  'failedQueue.refund !== "2"', 'failedQueue.filtered !== "2"',
                  'failedQueue.page !== "3"', 'failedQueue.forbidden !== "2"',
                  'failedQueue.redacted !== "1"', 'failedQueue.unchanged !== "1"',
                  'failedQueue.audit !== "5"', 'failedQueue.reconciliation !== "1"',
                  'failedQueue.migration !== "1"', 'failedQueue.downgrade !== "1"',
                  'failedQueue.schema !== "1"']:
            self.assertIn(s, SMOKE + PLUGIN)

    def test_wp_layer_proof_and_view_execute_under_stubs(self):
        harness = ROOT / "tests/run-story167-wp-layer.php"
        self.assertTrue(harness.exists())
        harness_text = harness.read_text()
        # The harness seeds unrelated leftover failed and
        # dead-letter rows (simulating Story 164/165 leftovers)
        # before the proof runs, so a proof that asserted
        # global table totals could not pass here.
        for s in ["story164-leftover-attempt-8801", "story164-leftover-attempt-8802",
                  "story165-leftover-action-8803", "scoped counts"]:
            self.assertIn(s, harness_text)
        r = subprocess.run([PHP, str(harness)], capture_output=True, text=True, cwd=ROOT)
        self.assertEqual(r.returncode, 0, (r.stdout + r.stderr)[-3000:])
        self.assertIn("story167 wp-layer PASS", r.stdout)
        self.assertNotIn("Fatal error", r.stderr)

    def test_story_contract(self):
        for s in ["Story 167", "Issue 262", "dry-run", "test2 only", "live",
                  "Ask Check Decide Save Pick", "Story ask:",
                  "- ASK:", "- CHECK:", "- DECIDE:", "- SAVE:", "- PICK:",
                  "policy/gates.json", "administrator only",
                  "unavailable, never invented",
                  "no truthy", "Fixture proof is not live"]:
            self.assertIn(s, STORY)


if __name__ == "__main__":
    unittest.main()
