"""Story 141 (DEF-088): guest public cache, private no-store."""
import json, pathlib, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
DASH = (R / "wp-content/plugins/example-hello-v2/src/FactoryDashboard.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
SMOKE = (R / "scripts/staging_smoke.mjs").read_text()
STORY = (R / "stories/STORY-141-performance-cache.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story141(unittest.TestCase):
    def test_allowlist_and_private_guards(self):
        block = PHP[PHP.index("function chilly_public_cache_allowed"):PHP.index("/**\n * Story 20:")]
        for marker in ["'GET' !== $method", "array() !== $_GET", "array() !== $_COOKIE",
                       "HTTP_AUTHORIZATION", "is_user_logged_in()", "is_admin()",
                       "wp_doing_ajax()", "REST_REQUEST", "is_front_page()",
                       "'destinations' === $path", "is_post_type_archive( 'product' )",
                       "is_tax( 'product_cat' )", "is_singular( 'product' )",
                       "is_search()", "is_404()"]:
            self.assertIn(marker, block)
    def test_headers_and_purge_only_on_deploy(self):
        block = PHP[PHP.index("function chilly_public_cache_allowed"):PHP.index("/**\n * Story 20:")]
        self.assertIn("public, max-age=60, s-maxage=300, stale-while-revalidate=600", block)
        self.assertIn("X-LiteSpeed-Cache-Control: public,max-age=300", block)
        self.assertIn("chilly_public_cache_final_headers", block)
        self.assertIn("headers_list()", block)
        self.assertIn("chilly_public_cache_veto", block)
        self.assertIn("chilly_public_cache_purge();", PHP)
        self.assertIn("chilly_private_cache_headers", block)
        self.assertIn("ob_start( null, 0 )", block)
        self.assertIn("http_response_code()", block)
        self.assertIn("is_feed()", block)
        self.assertIn("nocache_headers()", block)
        self.assertEqual(block.count("X-LiteSpeed-Purge"), 1)  # purge helper only
        self.assertIn("200 === $result['status']", DASH)
        self.assertIn("header( 'X-LiteSpeed-Purge: *' )", DASH)
    def test_qa_smoke_story_defect_saved(self):
        self.assertIn("cache-141-public-private", QA)
        self.assertIn("cache-141", SMOKE)
        self.assertIn("DEF-088", STORY)
        self.assertTrue(any(d["id"] == "DEF-088" for d in DEFECTS["defects"]))
if __name__ == "__main__":
    unittest.main()

class Story141VetoExecutable(unittest.TestCase):
    def test_veto_decision(self):
        php = shutil.which("php")
        if not php:
            self.skipTest("php not local; CI runs this executable check")
        code = r"""
require $argv[1];
$own = chilly_public_cache_own_headers();
$cases = [
  [chilly_public_cache_veto($own, true, 200, false), false],
  [chilly_public_cache_veto(array_merge($own, ['Set-Cookie: x=1']), true, 200, false), true],
  [chilly_public_cache_veto(array_merge($own, ['Cache-Control: private']), true, 200, false), true],
  [chilly_public_cache_veto(array_merge($own, ['X-LiteSpeed-Cache-Control: no-cache,other']), true, 200, false), true],
  [chilly_public_cache_veto($own, true, 404, false), true],
  [chilly_public_cache_veto($own, false, 200, false), true],
  [chilly_public_cache_veto($own, true, 200, true), true],
];
foreach ($cases as $i => $c) { if ($c[0] !== $c[1]) { fwrite(STDERR, "case $i\n"); exit(1); } }
echo "veto-ok\n";
"""
        out = subprocess.run([php, "-r", code, str(R / "wp-content/plugins/example-hello-v2/src/PublicCache.php")],
                             capture_output=True, text=True)
        self.assertEqual(out.returncode, 0, out.stderr)
        self.assertIn("veto-ok", out.stdout)
