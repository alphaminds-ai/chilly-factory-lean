"""Story 59: compatibility page console error. The hand-rolled
/compatibility/ route must render header/footer template parts
before wp_head(), so the navigation block's script module
(@wordpress/interactivity) is enqueued before WordPress prints
the import map in the head. QA errors must name their page."""
import pathlib, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
class Story59(unittest.TestCase):
    def test_parts_render_before_wp_head(self):
        php = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")
        code = r'''
define("ABSPATH", "/tmp/");
$GLOBALS["order"] = [];
function add_action(...$a) {} function add_shortcode(...$a) {}
function add_filter(...$a) {}
function __($s, $d = null) { return $s; }
function esc_html__($s, $d = null) { return $s; }
function esc_attr__($s, $d = null) { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_url($s) { return $s; }
function home_url($p = "") { return "https://test2.example" . $p; }
function get_language_attributes() { return 'lang="en"'; }
function get_bloginfo($k) { return "UTF-8"; }
function status_header($c) { $GLOBALS["order"][] = "status:$c"; }
function wp_unslash($v) { return $v; }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
// Rendering a template part enqueues its block script modules,
// exactly as wp:navigation enqueues @wordpress/interactivity.
function do_blocks($b) {
    $slug = str_contains($b, '"header"') ? "header" : "footer";
    $GLOBALS["order"][] = "render:$slug";
    return "<div data-part=\"$slug\"></div>";
}
// wp_head prints the script-module import map for modules
// enqueued by this point; later modules get no entry.
function wp_head() { $GLOBALS["order"][] = "wp_head"; echo "<!--head-->"; }
function wp_footer() { $GLOBALS["order"][] = "wp_footer"; echo "<!--foot-->"; }
$_SERVER["REQUEST_URI"] = "/compatibility/";
require "wp-content/themes/chilly-lean/functions.php";
// The route exits; run it in a shutdown-safe way via output
// buffering in a child is overkill: it echoes then exits, so
// assert order from a marker printed by wp_footer instead.
register_shutdown_function(function () {
    $o = $GLOBALS["order"];
    $head = array_search("wp_head", $o, true);
    foreach (["render:header", "render:footer"] as $part) {
        $at = array_search($part, $o, true);
        if ($at === false || $head === false || $at > $head) {
            fwrite(STDERR, "ORDER FAIL $part after wp_head: " . implode(",", $o) . "\n");
            exit(3);
        }
    }
    echo "\nORDER OK " . implode(",", $o) . "\n";
});
chilly_lean_compatibility_page();
'''
        out = subprocess.run([php, "-d", "zend.assertions=1", "-d",
                              "assert.exception=1", "-r", code],
                             cwd=R, capture_output=True, text=True)
        self.assertEqual(out.returncode, 0, out.stderr + out.stdout)
        self.assertIn("ORDER OK", out.stdout)
        # Header still printed before main, footer after it.
        body = out.stdout
        self.assertLess(body.index('data-part="header"'),
                        body.index("data-compatibility-check"))
        self.assertLess(body.index("data-compatibility-check"),
                        body.index('data-part="footer"'))
    def test_qa_errors_name_their_page_no_whitelist(self):
        qa = (R / "qa-uiux/run.mjs").read_text()
        self.assertIn("errors.push(`${page.url()} :: ${m.text()}`)", qa)
        self.assertIn("errors.push(`${page.url()} :: ${String(e)}`)", qa)
        # Clause unchanged: zero errors, nothing filtered out.
        self.assertIn('rec("console-errors", view.name, errors.length === 0', qa)
        self.assertNotIn("interactivity", qa)
        fn = (T / "functions.php").read_text()
        self.assertNotIn("wp_dequeue_script_module", fn)
if __name__ == "__main__": unittest.main()
