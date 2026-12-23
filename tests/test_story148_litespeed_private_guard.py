"""Story 148 (DEF-094): LiteSpeed private guard, public still cached."""
import json, pathlib, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
PUB = (R / "wp-content/plugins/example-hello-v2/src/PublicCache.php").read_text()
DASH = (R / "wp-content/plugins/example-hello-v2/src/FactoryDashboard.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-148-litespeed-private-guard.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story148(unittest.TestCase):
    def test_guard_block_rules(self):
        for marker in ["# BEGIN Chilly Cache Guard", "<IfModule LiteSpeed>",
                       "login|wallet|partner|affiliate|cart|checkout|my-account",
                       "factory-dashboard|wp-admin|wp-json|wp-login",
                       "RewriteCond %{REQUEST_METHOD} !^GET$",
                       "RewriteCond %{QUERY_STRING} .",
                       "RewriteCond %{HTTP_COOKIE} .",
                       "RewriteCond %{HTTP_AUTHORIZATION} .",
                       "E=cache-control:no-cache,E=no-lscache:1"]:
            self.assertIn(marker, PUB)
    def test_shutdown_reassert_and_nocache(self):
        self.assertIn("chilly_cache_shutdown_headers", PHP)
        self.assertIn("add_action( 'shutdown', 'chilly_cache_shutdown_headers', PHP_INT_MAX )", PHP)
        self.assertIn("litespeed_control_set_nocache", PHP)
        self.assertIn("chilly_public_cache_final", PHP)
        # Public upgrade still exists for guest allowlist only.
        self.assertIn("X-LiteSpeed-Cache-Control: public,max-age=300", PHP)
    def test_deploy_ensure_installs_then_purges(self):
        self.assertIn("chilly_cache_guard_install", DASH)
        self.assertIn("cache-guard-failed", DASH)
        self.assertIn("header( 'X-LiteSpeed-Purge: *' )", DASH)
        self.assertIn("test2.blackbyte.net", DASH)
    def test_qa_story_defect_saved(self):
        self.assertIn("cache-141-public-private", QA)
        self.assertIn("DEF-094", STORY)
        self.assertTrue(any(d["id"] == "DEF-094" for d in DEFECTS["defects"]))
    def test_guard_merge_executable(self):
        php = shutil.which("php")
        if not php:
            self.skipTest("php not local; CI runs this executable check")
        code = r"""
require $argv[1];
$existing = "# BEGIN LiteSpeed\nCacheLookup on\n# END LiteSpeed\n# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n";
$merged = chilly_cache_guard_merge($existing);
if (!str_starts_with($merged, "# BEGIN Chilly Cache Guard\n")) { fwrite(STDERR, "not prepended\n"); exit(1); }
if (!str_ends_with($merged, $existing)) { fwrite(STDERR, "existing not preserved\n"); exit(1); }
if (chilly_cache_guard_merge($merged) !== $merged) { fwrite(STDERR, "not idempotent\n"); exit(1); }
$dir = sys_get_temp_dir() . '/chilly148-' . getmypid();
mkdir($dir);
file_put_contents($dir . '/.htaccess', $existing);
if (!chilly_cache_guard_install($dir . '/.htaccess', $dir . '/backup.txt')) { fwrite(STDERR, "install failed\n"); exit(1); }
if (file_get_contents($dir . '/.htaccess') !== $merged) { fwrite(STDERR, "installed mismatch\n"); exit(1); }
if (file_get_contents($dir . '/backup.txt') !== $existing) { fwrite(STDERR, "backup mismatch\n"); exit(1); }
if (!chilly_cache_guard_install($dir . '/.htaccess', $dir . '/backup.txt')) { fwrite(STDERR, "reinstall failed\n"); exit(1); }
if (chilly_cache_guard_install($dir . '/missing/.htaccess')) { fwrite(STDERR, "missing must refuse\n"); exit(1); }
unlink($dir . '/.htaccess'); unlink($dir . '/backup.txt'); rmdir($dir);
echo "guard-ok\n";
"""
        out = subprocess.run([php, "-r", code, str(R / "wp-content/plugins/example-hello-v2/src/PublicCache.php")],
                             capture_output=True, text=True)
        self.assertEqual(out.returncode, 0, out.stderr)
        self.assertIn("guard-ok", out.stdout)
if __name__ == "__main__":
    unittest.main()
