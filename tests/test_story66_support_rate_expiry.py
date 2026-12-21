"""Story 66: support rate counters expire (DEF-026).

PHP is not executed here. The boundary model below mirrors the exact
name, cutoff and pattern the PHP uses, and the shape assertions tie the
PHP to that model, following the existing test pattern in this repo.
"""
import datetime, pathlib, re, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
STORY = (R / "stories/STORY-66-support-rate-expiry.md").read_text()
DEFECTS = (R / "policy/defects.json").read_text()
BLOCK = P.split("Story 66 (DEF-026)")[1].split("function chilly_support_ticket")[0]
VALID = re.compile(r"^chilly_support_rate_20[0-9]{8}_[0-9a-f]{32}$")
H = "a" * 32

def deleted(name, now):
    """Mirror the cleanup SQL: prefix scope, older than previous hour,
    or not the valid new format (old-format and corrupt rows)."""
    if not name.startswith("chilly_support_rate_"):
        return False
    cutoff = "chilly_support_rate_" + (now - datetime.timedelta(hours=1)).strftime("%Y%m%d%H")
    return name < cutoff or not VALID.match(name)

class Story66(unittest.TestCase):
    def test_name_bucket_and_hash(self):
        self.assertIn("$bucket = gmdate( 'YmdH' )", BLOCK)
        self.assertIn("'chilly_support_rate_' . $bucket . '_' . md5( $ip . '|' . $bucket )", BLOCK)
        # Old unreadable-bucket construction is gone everywhere.
        self.assertNotIn("'chilly_support_rate_' . md5(", P)
        # No raw IP or email in the name: only the hash is appended.
        name_fn = BLOCK.split("function chilly_support_rate_count")[0]
        self.assertNotIn("$email", name_fn)
        self.assertEqual(name_fn.count("$ip"), 2)  # parameter and hash input
    def test_window_boundary(self):
        now = datetime.datetime(2026, 12, 21, 20, 53, tzinfo=datetime.timezone.utc)
        self.assertFalse(deleted(f"chilly_support_rate_2026122120_{H}", now))  # current
        self.assertFalse(deleted(f"chilly_support_rate_2026122119_{H}", now))  # previous
        self.assertTrue(deleted(f"chilly_support_rate_2026122118_{H}", now))   # expired
        self.assertTrue(deleted(f"chilly_support_rate_2026122023_{H}", now))
        self.assertFalse(deleted(f"chilly_support_rate_2026122121_{H}", now))  # future kept
        # Year boundary: previous hour is last year, still kept.
        ny = datetime.datetime(2027, 1, 1, 0, 10, tzinfo=datetime.timezone.utc)
        self.assertFalse(deleted(f"chilly_support_rate_2026123123_{H}", ny))
        self.assertTrue(deleted(f"chilly_support_rate_2026123122_{H}", ny))
        # The PHP cutoff is exactly previous-hour bucket, computed from time.
        self.assertIn("gmdate( 'YmdH', time() - HOUR_IN_SECONDS )", BLOCK)
        self.assertIn("option_name < %s", BLOCK)
    def test_cleanup_bounded_cron(self):
        self.assertIn("ORDER BY option_name LIMIT 100", BLOCK)
        self.assertEqual(BLOCK.count("DELETE FROM {$wpdb->options}"), 1)
        self.assertIn("$wpdb->esc_like( 'chilly_support_rate_' ) . '%'", BLOCK)
        self.assertIn("wp_schedule_event( time(), 'hourly', 'chilly_support_rate_cleanup_cron' )", BLOCK)
        self.assertIn("! wp_next_scheduled( 'chilly_support_rate_cleanup_cron' )", BLOCK)
        self.assertIn("add_action( 'chilly_support_rate_cleanup_cron', 'chilly_support_rate_cleanup' )", BLOCK)
        self.assertIn("add_action( 'init', 'chilly_schedule_support_rate_cleanup', 5 )", BLOCK)
        # No cleanup query on the public submit path.
        handler = P.split("function chilly_support_ticket")[1].split("function chilly_chatbot")[0]  # Story 73: bound to the handler; login cleanup DELETE lives later in the file
        self.assertNotIn("chilly_support_rate_cleanup", handler)
        self.assertNotIn("DELETE FROM", handler)
    def test_old_and_corrupt_rows(self):
        now = datetime.datetime(2026, 12, 21, 20, 53, tzinfo=datetime.timezone.utc)
        self.assertTrue(deleted("chilly_support_rate_" + H, now))          # old format
        self.assertTrue(deleted("chilly_support_rate_garbage", now))       # corrupt
        self.assertTrue(deleted("chilly_support_rate_9999999999_" + H, now))
        self.assertFalse(deleted("chilly_support_rate_2026122120_" + H, now))
        self.assertFalse(deleted("chilly_rate_login_" + H, now))           # out of scope
        self.assertFalse(deleted("blogname", now))
        self.assertIn("option_name NOT REGEXP %s", BLOCK)
        self.assertIn("'^chilly_support_rate_20[0-9]{8}_[0-9a-f]{32}$'", BLOCK)
    def test_active_window_unchanged(self):
        # One shared counter: support form and delete-account request.
        self.assertEqual(P.count("function chilly_support_rate_count"), 1)
        self.assertIn("$count = chilly_support_rate_count( $ip )", P)
        self.assertIn("$valid && $count <= 5", P)
        wrapper = P.split("function chilly_delete_request_rate_count")[1].split("}")[0]
        self.assertIn("return chilly_support_rate_count( $ip )", wrapper)
        self.assertIn("chilly_delete_request_rate_count( $ip ) <= 5", P)
        # Atomic create-then-increment, autoload off, as before.
        self.assertIn("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", BLOCK)
        self.assertLess(BLOCK.index("INSERT IGNORE"), BLOCK.index("UPDATE {$wpdb->options}"))
    def test_fail_closed(self):
        # Corrupt value goes over the limit in the same atomic update.
        self.assertIn("CASE WHEN option_value REGEXP '^[0-9]+$' THEN option_value + 1 ELSE 6 END", BLOCK)
        # Unknown storage is over the limit, never a free pass.
        self.assertIn("null === $value || '' !== chilly_db_last_error() || ! is_numeric( $value )", BLOCK)
        self.assertIn("{ return 6; }", BLOCK)
        self.assertNotIn("(int) $wpdb->get_var", BLOCK)
        # Write failures fail closed (same pattern as SEC73-1): each write
        # result and last_error checked before SELECT can clear last_error
        # and read back a stale under-limit count.
        self.assertIn("$inserted = $wpdb->query(", BLOCK)
        self.assertIn("false === $inserted || '' !== chilly_db_last_error()", BLOCK)
        self.assertIn("$updated = $wpdb->query(", BLOCK)
        self.assertIn("false === $updated || 1 !== (int) $updated || '' !== chilly_db_last_error()", BLOCK)
        self.assertLess(BLOCK.index("false === $inserted"), BLOCK.index("UPDATE {$wpdb->options}"))
        self.assertLess(BLOCK.index("false === $updated"), BLOCK.index("SELECT option_value"))
        # Typed accessor, no PHPStan ignore (CI 50888509320): PHPStan
        # narrows $wpdb->last_error to '' after the first check, so the
        # counters read it fresh through a string-returning helper.
        self.assertIn("function chilly_db_last_error(): string {", P)
        self.assertIn("return (string) $wpdb->last_error;", P)
        self.assertIn("@phpstan-impure", P)
        self.assertEqual(BLOCK.count("chilly_db_last_error()"), 3)
    def test_contract_and_defect(self):
        for marker in ["DEF-026", "issue #95", "WP-Cron", "100", "fail closed",
                       "chilly_rate_", "QA clause: none added"]:
            self.assertIn(marker, STORY, marker)
        self.assertIn('"id": "DEF-026"', DEFECTS)
        self.assertIn("tests/test_story66_support_rate_expiry.py", DEFECTS)
if __name__ == "__main__":
    unittest.main()
