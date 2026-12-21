"""Story 73: login rate counters expire (DEF-033).

PHP is not executed here. The boundary model below mirrors the exact
name, cutoff and pattern the PHP uses, and the shape assertions tie the
PHP to that model, following the Story 66 test pattern in this repo.
"""
import datetime, json, pathlib, re, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
STORY = (R / "stories/STORY-73-login-rate-expiry.md").read_text()
DEFECTS = (R / "policy/defects.json").read_text()
BLOCK = P.split("Story 73 (DEF-033)")[1].split("function chilly_login_shortcode")[0]
BUCKETS = ("login", "loginmail", "verify", "verifymail", "codeattempt")
VALID = re.compile(
    r"^chilly_rate_20[0-9]{8}_(login|loginmail|verify|verifymail|codeattempt)_[0-9a-f]{32}$")
H = "a" * 32

def deleted(name, now):
    """Mirror the cleanup SQL: prefix scope, older than previous hour,
    or not the valid new format (old-format and corrupt rows)."""
    if not name.startswith("chilly_rate_"):
        return False
    cutoff = "chilly_rate_" + (now - datetime.timedelta(hours=1)).strftime("%Y%m%d%H")
    return name < cutoff or not VALID.match(name)

class Story73(unittest.TestCase):
    def test_name_bucket_and_hash(self):
        self.assertIn("$hour = gmdate( 'YmdH' )", BLOCK)
        self.assertIn(
            "'chilly_rate_' . $hour . '_' . $bucket . '_' . md5( $identifier . '|' . $hour )",
            BLOCK)
        # Old unreadable-bucket construction is gone everywhere.
        self.assertNotIn("'chilly_rate_' . $bucket . '_' . md5(", P)
        # No raw IP or email in the name: only the hash is appended.
        name_fn = BLOCK.split("function chilly_rate_count")[0]
        self.assertNotIn("$email", name_fn)
        self.assertNotIn("$ip", name_fn)
        self.assertEqual(name_fn.count("$identifier"), 2)  # parameter and hash input
        # Callers hash email and code before they reach the counter.
        self.assertIn("chilly_rate_count( 'loginmail', md5( strtolower( $email ) ) )", P)
        self.assertIn("chilly_rate_count( 'verifymail', md5( strtolower( $email ) ) )", P)
        self.assertIn("md5( strtolower( $email ) . '|' . (string) ( $data['hash'] ?? '' ) )", P)
    def test_window_boundary(self):
        now = datetime.datetime(2026, 12, 21, 20, 53, tzinfo=datetime.timezone.utc)
        for bucket in BUCKETS:
            self.assertFalse(deleted(f"chilly_rate_2026122120_{bucket}_{H}", now))  # current
            self.assertFalse(deleted(f"chilly_rate_2026122119_{bucket}_{H}", now))  # previous
            self.assertTrue(deleted(f"chilly_rate_2026122118_{bucket}_{H}", now))   # expired
            self.assertFalse(deleted(f"chilly_rate_2026122121_{bucket}_{H}", now))  # future kept
        self.assertTrue(deleted(f"chilly_rate_2026122023_login_{H}", now))
        # Year boundary: previous hour is last year, still kept.
        ny = datetime.datetime(2027, 1, 1, 0, 10, tzinfo=datetime.timezone.utc)
        self.assertFalse(deleted(f"chilly_rate_2026123123_verify_{H}", ny))
        self.assertTrue(deleted(f"chilly_rate_2026123122_verify_{H}", ny))
        # The PHP cutoff is exactly previous-hour bucket, computed from time.
        self.assertIn("gmdate( 'YmdH', time() - HOUR_IN_SECONDS )", BLOCK)
        self.assertIn("option_name < %s", BLOCK)
    def test_cleanup_bounded_cron(self):
        self.assertIn("ORDER BY option_name LIMIT 100", BLOCK)
        self.assertEqual(BLOCK.count("DELETE FROM {$wpdb->options}"), 1)
        self.assertIn("$wpdb->esc_like( 'chilly_rate_' ) . '%'", BLOCK)
        self.assertIn("wp_schedule_event( time(), 'hourly', 'chilly_rate_cleanup_cron' )", BLOCK)
        self.assertIn("! wp_next_scheduled( 'chilly_rate_cleanup_cron' )", BLOCK)
        self.assertIn("add_action( 'chilly_rate_cleanup_cron', 'chilly_rate_cleanup' )", BLOCK)
        self.assertIn("add_action( 'init', 'chilly_schedule_rate_cleanup', 5 )", BLOCK)
        # No cleanup query on the public login submit paths.
        for fn, nxt in [("function chilly_email_code_request", "function chilly_email_code_verify"),
                        ("function chilly_email_code_verify", "function chilly_affiliate_attribution")]:
            handler = P.split(fn)[1].split(nxt)[0]
            self.assertNotIn("chilly_rate_cleanup", handler)
            self.assertNotIn("DELETE FROM", handler)
    def test_old_and_corrupt_rows(self):
        now = datetime.datetime(2026, 12, 21, 20, 53, tzinfo=datetime.timezone.utc)
        for bucket in BUCKETS:  # old format, one per bucket
            self.assertTrue(deleted(f"chilly_rate_{bucket}_{H}", now))
        self.assertTrue(deleted("chilly_rate_garbage", now))              # corrupt
        self.assertTrue(deleted("chilly_rate_9999999999_login_" + H, now))
        self.assertTrue(deleted("chilly_rate_2026122120_unknown_" + H, now))  # bad bucket
        self.assertFalse(deleted("chilly_rate_2026122120_login_" + H, now))
        # Support counters and single-use code claims are out of scope.
        self.assertFalse(deleted("chilly_support_rate_2026122118_" + H, now))
        self.assertFalse(deleted("chilly_code_used_" + H, now))
        self.assertFalse(deleted("blogname", now))
        self.assertIn("option_name NOT REGEXP %s", BLOCK)
        self.assertIn(
            "'^chilly_rate_20[0-9]{8}_(login|loginmail|verify|verifymail|codeattempt)_[0-9a-f]{32}$'",
            BLOCK)
    def test_active_window_unchanged(self):
        # Every active limit is exactly as before Story 73.
        self.assertIn("$rate = chilly_rate_count( 'login', $ip )", P)
        self.assertIn("$rate <= 10 && $email_rate <= 5", P)
        self.assertIn("$rate = chilly_rate_count( 'verify', $ip )", P)
        self.assertIn("$rate <= 20 && $email_rate <= 20", P)
        self.assertIn("if ( $attempts > 5 )", P)
        self.assertEqual(P.count("function chilly_rate_count"), 1)
        # Atomic create-then-increment, autoload off, as before.
        self.assertIn("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", BLOCK)
        self.assertLess(BLOCK.index("INSERT IGNORE"), BLOCK.index("UPDATE {$wpdb->options}"))
    def test_fail_closed(self):
        # Corrupt value goes over every limit (max 20) in the same update.
        self.assertIn("CASE WHEN option_value REGEXP '^[0-9]+$' THEN option_value + 1 ELSE 21 END", BLOCK)
        # Unknown storage is over the limit, never a free pass.
        self.assertIn("null === $value || '' !== chilly_db_last_error() || ! is_numeric( $value )", BLOCK)
        self.assertIn("{ return 21; }", BLOCK)
        self.assertNotIn("(int) $wpdb->get_var", BLOCK)
        # Unknown bucket fails closed and writes nothing cleanup would eat.
        self.assertIn(
            "in_array( $bucket, array( 'login', 'loginmail', 'verify', 'verifymail', 'codeattempt' ), true )",
            BLOCK)
        self.assertLess(BLOCK.index("in_array( $bucket"), BLOCK.index("INSERT IGNORE"))
        # SEC73-1: write failures fail closed. Each write result and
        # last_error are checked immediately, before a later SELECT can
        # clear last_error and read back a stale under-limit count.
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
        # No discarded counter write remains in either rate helper.
        self.assertNotIn("\t$wpdb->query( $wpdb->prepare( \"INSERT IGNORE", P)
        self.assertNotIn("\t$wpdb->query( $wpdb->prepare( \"UPDATE {$wpdb->options} SET option_value = CASE", P)
    def test_contract_and_defect(self):
        for marker in ["DEF-033", "DEF-034", "issue #109", "WP-Cron", "100",
                       "fail closed", "50887909593",
                       "chilly_support_rate_", "QA clause: none added",
                       "Ask Check Decide Save Pick", "Story 73"]:
            self.assertIn(marker, STORY, marker)
        # Presence and order only, never exact last or exact total
        # (DEF-034): later defects may be appended after these.
        defects = json.loads(DEFECTS)["defects"]
        ids = [d["id"] for d in defects]
        self.assertEqual(len(ids), len(set(ids)))
        self.assertEqual(ids, sorted(ids))  # append order preserved
        for def_id in ("DEF-031", "DEF-032", "DEF-033", "DEF-034"):
            self.assertIn(def_id, ids)
        self.assertLess(ids.index("DEF-032"), ids.index("DEF-033"))
        self.assertLess(ids.index("DEF-033"), ids.index("DEF-034"))
        i33 = ids.index("DEF-033")
        self.assertEqual(ids[i33 - 2:i33 + 1],
                         ["DEF-031", "DEF-032", "DEF-033"])
        for def_id in ("DEF-033", "DEF-034"):
            rows = [d for d in defects if d["id"] == def_id]
            self.assertEqual([d["test"] for d in rows],
                             ["tests/test_story73_login_rate_expiry.py"])
    def test_no_brittle_def_tail_assertions(self):
        # DEF-034 guard: no test may pin the defect register tail or
        # total, so appending a defect never breaks an older story.
        # Patterns are built in pieces so this guard does not match
        # its own source.
        tail = re.compile(
            r"(?:ids|defects)" + r"\s*\[\s*-1\s*\]"
            r"|\[\s*-1\s*\]\s*\[\s*[\"']id[\"']\s*\]"
            r"|len\(ids\)\s*,\s*\d+")
        offenders = []
        for path in sorted((R / "tests").glob("test_*.py")):
            for lineno, line in enumerate(
                    path.read_text().splitlines(), 1):
                if tail.search(line):
                    offenders.append(f"{path.name}:{lineno}")
        self.assertEqual(offenders, [])
if __name__ == "__main__":
    unittest.main()
