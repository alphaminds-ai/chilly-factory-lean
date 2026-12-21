"""Story 57: phone compatibility check page. Unlocked + eSIM
guidance, EID dial code, general brand/model guidance labelled
check manufacturer, honest unknown, no personal data, linked
from header/footer/destination fine print."""
import pathlib, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
class Story57(unittest.TestCase):
    def test_render_guidance_no_collection(self):
        php = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")
        code = r'''
define("ABSPATH", "/tmp/");
function add_action(...$a) {} function add_shortcode(...$a) {}
function add_filter(...$a) {}
function __($s, $d = null) { return $s; }
function esc_html__($s, $d = null) { return $s; }
function esc_attr__($s, $d = null) { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_url($s) { return $s; }
function home_url($p = "") { return "https://test2.example" . $p; }
require "wp-content/themes/chilly-lean/functions.php";
$html = chilly_lean_compatibility();
foreach ([
  'data-compatibility-check="live"', "carrier-unlocked",
  "Add eSIM", "*#06#", "EID", "check the manufacturer",
  "general guidance", "variants differ",
  "cannot check your exact phone", "unknown",
  "Do not share your EID or IMEI", "/shop/",
] as $want) { assert(str_contains($html, $want), "missing $want"); }
// No personal data collection and no fake result.
assert(!str_contains($html, "<form"), "form present");
assert(!str_contains($html, "<input"), "input present");
assert(!str_contains($html, "is compatible"), "fake verdict");
echo "render OK";
'''
        out = subprocess.run([php, "-d", "zend.assertions=1", "-d",
                              "assert.exception=1", "-r", code],
                             cwd=R, capture_output=True, text=True)
        self.assertEqual(out.returncode, 0, out.stderr + out.stdout)
        self.assertIn("render OK", out.stdout)
    def test_route_links_css_qa(self):
        fn = (T / "functions.php").read_text()
        for m in ["chilly_lean_compatibility_page", "'compatibility'",
                  "Check phone compatibility", "/compatibility/"]:
            self.assertIn(m, fn)
        self.assertIn("/compatibility/", (T / "parts/header.html").read_text())
        self.assertIn("/compatibility/", (T / "parts/footer.html").read_text())
        css = (T / "style.css").read_text()
        for m in [".chilly-compat", ".chilly-compat-card",
                  ".chilly-compat-code"]:
            self.assertIn(m, css)
        qa = (R / "qa-uiux/run.mjs").read_text()
        self.assertIn("data-compatibility-check-live", qa)
if __name__ == "__main__": unittest.main()
