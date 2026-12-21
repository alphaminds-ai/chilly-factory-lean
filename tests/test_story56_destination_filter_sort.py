"""Story 56: destination list filter/sort. Rows carry live plan
count + least price from the Story 53 index; sort by name, lowest
price or most plans; filter by name with honest empty state.
Nothing hardcoded, hero search untouched."""
import pathlib, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
class Story56(unittest.TestCase):
    def test_render_controls_and_live_meta(self):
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
function is_wp_error($t) { return false; }
function taxonomy_exists($t) { return true; }
function post_type_exists($t) { return true; }
function get_transient($k) { return [
  ["name" => "Japan", "url" => "/product-category/japan/", "plans" => 55, "minPriceUsd" => 1.25],
  ["name" => "India", "url" => "/product-category/india/", "plans" => 28, "minPriceUsd" => 0.99],
]; }
function get_terms($a) { return [
  (object) ["name" => "India", "slug" => "india"],
  (object) ["name" => "Japan", "slug" => "japan"],
  (object) ["name" => "Nowhere Land", "slug" => "nowhere-land"],
]; }
function get_term_link($t) { return "/product-category/" . $t->slug . "/"; }
require "wp-content/themes/chilly-lean/functions.php";
$html = chilly_lean_destinations();
foreach ([
  'data-destination-sort-filter="live"',
  'class="chilly-dest-filter"', 'class="chilly-dest-sort"',
  'value="name"', 'value="price"', 'value="plans"',
  'data-dest-name="Japan"', 'data-dest-plans="55"',
  'data-dest-min-price-usd="1.25"', 'data-chilly-price-usd="1.25"',
  '55 plans', 'data-dest-name="Nowhere Land"',
  'data-dest-min-price-usd=""', 'role="status"',
  'No destinations match your filter.',
] as $want) { assert(str_contains($html, $want), "missing $want"); }
// No invented meta for the destination absent from the live index.
assert(substr_count($html, "chilly-dest-meta") === 2);
echo "render OK";
'''
        out = subprocess.run([php, "-d", "zend.assertions=1", "-d",
                              "assert.exception=1", "-r", code],
                             cwd=R, capture_output=True, text=True)
        self.assertEqual(out.returncode, 0, out.stderr + out.stdout)
        self.assertIn("render OK", out.stdout)
    def test_js_sort_filter_and_css(self):
        js = (T / "assets/search-header.js").read_text()
        for m in [".chilly-dest-wrap", "chilly-dest-sort",
                  "chilly-dest-filter", "chilly-dest-empty",
                  "chilly-dest-status", "localeCompare",
                  "data-dest-min-price-usd", "data-dest-plans"]:
            self.assertIn(m, js)
        # Filter narrows in place; it must not navigate like search.
        block = js.split(".chilly-dest-wrap", 1)[1]
        self.assertNotIn("window.location", block)
        css = (T / "style.css").read_text()
        for m in [".chilly-dest-controls", ".chilly-dest-list li[hidden]",
                  ".chilly-dest-meta"]:
            self.assertIn(m, css)
    def test_qa_marker(self):
        qa = (R / "qa-uiux/run.mjs").read_text()
        self.assertIn("data-destination-sort-filter-live", qa)
if __name__ == "__main__": unittest.main()
