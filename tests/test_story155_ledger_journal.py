import pathlib, re, unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
CORE = (ROOT / "wp-content/plugins/example-hello-v2/src/DoubleEntryLedger.php").read_text()
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
STORY = (ROOT / "stories/STORY-155-ledger-journal.md").read_text()


class T(unittest.TestCase):
    def test_schema_and_tables(self):
        for s in ["SCHEMA_VERSION = 1", "chilly_ledger_journals", "chilly_ledger_legs",
                  "UNIQUE KEY idempotency_key (idempotency_key)", "payload_hash CHAR(64)",
                  "total_cents BIGINT", "reverses_journal_id", "cents BIGINT NOT NULL",
                  "chilly_ledger_schema_version", "dbDelta"]:
            self.assertIn(s, PLUGIN + CORE)
        # Integer cents only: no float money column in the new DDL.
        self.assertNotRegex(CORE, r"(?i)\b(FLOAT|DOUBLE|DECIMAL)\s*\(")

    def test_balanced_validation(self):
        for s in ["count( $legs ) < 2", "0 === $leg['cents']", "0 !== $sum",
                  "journal legs do not balance", "invalid leg account",
                  "invalid currency", "invalid idempotency key"]:
            self.assertIn(s, CORE)

    def test_replay_and_mismatch(self):
        for s in ["payloadHash", "hash_equals", "'duplicate'", "'mismatch'",
                  "INSERT IGNORE INTO $journals"]:
            self.assertIn(s, PLUGIN + CORE)
        # Canonical hash covers kind, currency, owner ids and cents.
        for s in ["$kind . '|' . $currency", "$leg['user_id']", "$leg['org_id']",
                  "$leg['cents']", "sort( $parts"]:
            self.assertIn(s, CORE)
        # Proof replays amount, user, organisation and currency.
        self.assertIn("'mismatches' => $mismatches", PLUGIN)
        self.assertIn("story155-proof-journal", PLUGIN)

    def test_transaction_rollback_on_failed_leg(self):
        post = PLUGIN.split("function chilly_ledger_post_journal")[1].split(
            "function chilly_ledger_journal_proof")[0]
        self.assertIn("START TRANSACTION", post)
        self.assertIn("1 !== (int) $leg_inserted", post)
        self.assertIn("ROLLBACK", post)
        self.assertIn("COMMIT", post)
        self.assertIn("story155-proof-rollback", PLUGIN)

    def test_append_only_correction(self):
        # No update or delete path touches journals or legs.
        self.assertNotRegex(PLUGIN, r"(?i)(UPDATE|DELETE FROM)\s+\$journals")
        self.assertNotRegex(PLUGIN, r"(?i)(UPDATE|DELETE FROM)\s+\$legs_table")
        self.assertNotRegex(PLUGIN, r"(?i)(UPDATE|DELETE FROM)[^;]*chilly_ledger_(journals|legs)")
        for s in ["reversalLegs", "'correction'", "reverses_journal_id"]:
            self.assertIn(s, PLUGIN + CORE)

    def test_migration_idempotent_and_downgrade_proof(self):
        for s in ["chilly_ledger_journal_migrate();\n\tchilly_ledger_journal_migrate();",
                  "dropSql", "shadow155", "DROP TABLE IF EXISTS"]:
            self.assertIn(s, PLUGIN + CORE)
        # Downgrade SQL is proof-only on shadow tables, never hooked
        # against the real tables.
        self.assertNotIn("dropSql( $journals", PLUGIN)

    def test_parallel_claim_proof(self):
        for s in ["innodb_lock_wait_timeout = 2", "story155-proof-parallel",
                  "'parallel'   => $parallel_ok"]:
            self.assertIn(s, PLUGIN)

    def test_old_ledger_unchanged_no_double_count(self):
        # Dashboard and simulation still read the old single-entry
        # ledger; this story adds no bridge writes into it.
        self.assertIn("SUM(cents),0) FROM {$wpdb->prefix}chilly_ledger", PLUGIN)
        self.assertIn("'kind' => 'store_simulation'", PLUGIN)
        self.assertNotIn("chilly_ledger_post_journal( 'debit', 'USD', $legs, 'store-sim", PLUGIN)

    def test_test2_only_no_public_trigger(self):
        post = PLUGIN.split("function chilly_ledger_post_journal")[1].split(
            "function chilly_ledger_journal_proof")[0]
        self.assertIn("chilly_catalogue_host_ok()", post)
        self.assertNotIn("register_rest_route", PLUGIN)
        self.assertNotIn("wp_ajax_nopriv", PLUGIN)
        self.assertNotIn("admin_post_chilly_ledger", PLUGIN)

    def test_smoke_asserts_proof(self):
        for s in ["data-ledger-journal-proof", "ledgerJournalProof",
                  'journal.mismatches !== "4"', 'journal.parallel !== "1"']:
            self.assertIn(s, SMOKE + PLUGIN)

    def test_story_contract(self):
        for s in ["Story 155", "dry-run ON", "live parked",
                  "Ask Check Decide Save Pick", "nothing can double count"]:
            self.assertIn(s, STORY)


if __name__ == "__main__":
    unittest.main()
