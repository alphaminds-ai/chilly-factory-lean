import json
import pathlib
import shutil
import subprocess
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
DASH = (ROOT / "wp-content/plugins/example-hello-v2/src/FactoryDashboard.php").read_text()
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
QA = (ROOT / "qa-uiux/run.mjs").read_text()
CONTRACT = (ROOT / "stories/STORY-72-dashboard-locked.md").read_text()
DEFECTS = json.loads((ROOT / "policy/defects.json").read_text())

PHP_STUBS = r'''
define("ABSPATH", "/tmp/");
$GLOBALS["hooks"] = [];
function add_action($hook, $cb, $prio = 10) { $GLOBALS["hooks"][] = [$hook, $cb, $prio]; }
function add_shortcode($tag, $cb) { $GLOBALS["hooks"][] = ["shortcode:$tag", $cb, 0]; }
function esc_url($u) { return htmlspecialchars((string) $u, ENT_QUOTES); }
function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function home_url($p = "/") { return "https://test2.blackbyte.net" . $p; }
function wp_login_url($r = "") { return "https://test2.blackbyte.net/wp-login.php?redirect_to=" . urlencode((string) $r); }
function current_user_can($cap) { return false; }
require "wp-content/plugins/example-hello-v2/src/FactoryDashboard.php";
'''


def php_out(code):
    php = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")
    out = subprocess.run(
        [php, "-d", "zend.assertions=1", "-d", "assert.exception=1", "-r", PHP_STUBS + code],
        cwd=ROOT, capture_output=True, text=True)
    assert out.returncode == 0, out.stderr
    return out.stdout


class TestStory72(unittest.TestCase):
    def test_locked_decision_matrix(self):
        # Behaviour: only exact path, test2, GET/HEAD, non-admin,
        # ready private page intercepts; everything else truthful.
        out = php_out(r'''
$d = "chilly_factory_dashboard_locked_decision";
// host, method, path, home, can_manage, state, want
$cases = [
  [true, "GET", "/factory-dashboard/", "/", false, "ready", true],
  [true, "GET", "/factory-dashboard", "/", false, "ready", true],
  [true, "HEAD", "/factory-dashboard/", "/", false, "ready", true],
  [true, "GET", "/factory-dashboard/", "/", true, "ready", false],   // admin renders dashboard
  [true, "GET", "/factory-dashboard/", "/", false, "missing", false],
  [true, "GET", "/factory-dashboard/", "/", false, "invalid", false], // DEF-021 occupied/invalid
  [false, "GET", "/factory-dashboard/", "/", false, "ready", false],  // off-host
  [true, "POST", "/factory-dashboard/", "/", false, "ready", false],
  [true, "GET", "/factory-dashboard-2/", "/", false, "ready", false],
  [true, "GET", "/factory-dashboard/extra/", "/", false, "ready", false],
  [true, "GET", "/%66actory-dashboard/", "/", false, "ready", false],
  [true, "GET", "/", "/", false, "ready", false],
  [true, "GET", "/sub/factory-dashboard/", "/sub/", false, "ready", true],
  [true, "GET", "/factory-dashboard/", "/sub/", false, "ready", false],
];
foreach ($cases as $i => $c) {
  $got = $d($c[0], $c[1], $c[2], $c[3], $c[4], $c[5]);
  assert($got === $c[6], "case $i");
}
assert(in_array(["template_redirect", "chilly_factory_dashboard_locked_page", 1], $GLOBALS["hooks"], true), "hook");
echo "decision OK";
''')
        self.assertIn("decision OK", out)
        hook = DASH.split("function chilly_factory_dashboard_locked_page")[1].split("add_action")[0]
        for token in ("chilly_factory_dashboard_host_ok()",
                      "chilly_factory_dashboard_page_state()[0]",
                      "current_user_can( 'manage_options' )",
                      "status_header( 200 )",
                      "Cache-Control: no-store",
                      "wp_login_url( home_url( '/factory-dashboard/' ) )"):
            self.assertIn(token, hook)
        # Locked path never writes or publishes the page.
        for token in ("wp_insert_post", "wp_update_post", "'publish'"):
            self.assertNotIn(token, hook)
        self.assertIn(
            "add_action( 'template_redirect', 'chilly_factory_dashboard_locked_page', 1 )",
            DASH)

    def test_locked_html_no_data_no_assets(self):
        out = php_out(r'''
$h = chilly_factory_dashboard_locked_html(
  "https://test2.blackbyte.net/wp-login.php?redirect_to=x&y=1",
  "https://test2.blackbyte.net/");
assert(str_contains($h, 'data-factory-dashboard="locked"'), "locked marker");
assert(str_contains($h, "wp-login.php"), "login link");
assert(str_contains($h, "admin-only"), "truthful locked text");
assert(str_contains($h, "noindex"), "noindex");
foreach (["data-gates-acdsp", "Factory staging dashboard", "Awaiting approval",
          "generated_at", "source_head", "<script", "<link", "src="] as $bad) {
  assert(!str_contains($h, $bad), "leak/asset: $bad");
}
assert(!str_contains($h, "redirect_to=x&y=1"), "login url escaped");
echo "locked html OK";
''')
        self.assertIn("locked html OK", out)
        # Admin shortcode path unchanged: manage_options gate first.
        shortcode = DASH.split("function chilly_factory_dashboard()")[1].split("add_shortcode")[0]
        self.assertIn("current_user_can( 'manage_options' )", shortcode)
        self.assertIn("factory-status.json", shortcode)

    def test_smoke_qa_assert_200_locked_no_whitelist(self):
        # Smoke: anonymous 200 + locked + login, leak check kept.
        self.assertIn("dash.status !== 200", SMOKE)
        self.assertIn('data-factory-dashboard="locked"', SMOKE)
        self.assertIn("data-gates-acdsp", SMOKE)
        self.assertIn("leaks pipeline data to anonymous", SMOKE)
        self.assertIn("factory dashboard page not ready", SMOKE)
        # QA gates-acdsp: status 200 + locked + login, no panel/leak.
        self.assertIn("r.status() === 200", QA)
        self.assertIn("gatesQa.locked && gatesQa.login && !gatesQa.panel", QA)
        self.assertIn("factoryDashboardPage === \"ready\"", QA)
        # Console/failed assertions unchanged, no whitelist anywhere.
        self.assertIn('rec("console-errors", view.name, errors.length === 0', QA)
        self.assertIn('rec("failed-requests", view.name, failed.length === 0', QA)
        for src in (QA, SMOKE):
            self.assertNotIn("whitelist", src.lower())
            self.assertNotIn("allowlist", src.lower())

    def test_contract_acdsp_and_def032(self):
        for token in ("## Ask Check Decide Save Pick", "Story ask:", "- ASK:",
                      "- CHECK:", "- DECIDE:", "- SAVE:", "- PICK:",
                      "policy/gates.json", "Story 72", "DEF-032",
                      "50876350380", "d44ffea", "276", "284"):
            self.assertIn(token, CONTRACT)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(len(ids), len(set(ids)))
        # Presence and order only, never exact last (DEF-034): later
        # defects may be appended after DEF-032.
        self.assertIn("DEF-032", ids)
        self.assertEqual(ids, sorted(ids))  # append order preserved
        i32 = ids.index("DEF-032")
        self.assertGreaterEqual(i32, 2)
        self.assertEqual(ids[i32 - 2:i32 + 1],
                         ["DEF-030", "DEF-031", "DEF-032"])
        d32 = [d for d in DEFECTS["defects"] if d["id"] == "DEF-032"]
        self.assertEqual([d["test"] for d in d32],
                         ["tests/test_story72_dashboard_locked.py"])


if __name__ == "__main__":
    unittest.main()
