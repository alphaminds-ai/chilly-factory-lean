"""Story 101: Saily-mirror homepage declutter (DEF-062).

Sohail phone defects: cramped Pick your plan columns beside a
huge image, dense fine print, duplicated popular countries,
cramped filter/sort, raw India list below the footer, Ask and
Help covering content from opposite corners, dense cards.
Mirror hierarchy only; no copied assets, text or prices.
"""
import json, pathlib, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
FN = (T / "functions.php").read_text()
CSS = (T / "style.css").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-101-saily-mirror-homepage-"
         "declutter.md").read_text()
BOT = (R / "wp-content/plugins/chilly-chatbot"
       / "chilly-chatbot.php").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story101(unittest.TestCase):
    def test_home_decluttered_footer_last(self):
        self.assertIn("DEF-062", STORY)
        for tpl in ("front-page.html", "index.html"):
            html = (T / "templates" / tpl).read_text()
            order = [html.index(s) for s in (
                "hero-search", "destinations", "how-it-works",
                "why-cta", "questions", '"slug":"footer"')]
            self.assertNotIn("steps-faq", html, tpl)
            self.assertEqual(order, sorted(order), tpl)
            for gone in ("destination-picker", "regions",
                         "wp:query", "chilly-plan-grid",
                         "chilly-photo"):
                self.assertNotIn(gone, html, tpl)
        # Rendered heading order is requires-1, not only slug
        # order: hero, popular, how, why, questions.
        combined = "".join(
            (T / "patterns" / name).read_text() for name in (
                "hero-search.php", "destinations.php",
                "how-it-works.php", "why-cta.php",
                "questions.php"))
        headings = [combined.index(s) for s in (
            "Land connected", "Popular destinations",
            "Connected in three steps", "Built for travellers",
            "Questions")]
        self.assertEqual(headings, sorted(headings))
        self.assertFalse(
            (T / "patterns/steps-faq.php").exists())
        why = (T / "patterns/why-cta.php").read_text()
        self.assertNotIn("chilly-dark", why)
        self.assertEqual(why.count("chilly-card"), 3)
        dest = (T / "patterns/destinations.php").read_text()
        self.assertIn("chilly_lean_popular_destinations", dest)
        self.assertNotIn("chilly-tabs", dest)
    def test_popular_dedup_max8_show_all(self):
        php = shutil.which("php") or str(
            pathlib.Path.home() / "workspace/tools/bin/php")
        code = r'''
define("ABSPATH", "/tmp/");
function add_action(...$a) {}
function add_shortcode(...$a) {
  $GLOBALS["shortcodes"][$a[0]] = $a[1]; }
function add_filter(...$a) {}
function __($s, $d = null) { return $s; }
function esc_html__($s, $d = null) { return $s; }
function esc_attr__($s, $d = null) { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_url($s) { return $s; }
function home_url($p = "/") { return $p; }
function is_wp_error($t) { return false; }
function taxonomy_exists($t) { return true; }
function post_type_exists($t) { return true; }
$idx = [["name" => "India", "slug" => "india-regional",
         "url" => "/product-category/india-regional/",
         "plans" => 10, "minPriceUsd" => 2.50],
        ["name" => "India", "slug" => "india",
         "url" => "/product-category/india/",
         "plans" => 28, "minPriceUsd" => 0.99]];
for ($i = 1; $i <= 10; $i++) {
  $idx[] = ["name" => "Country $i", "slug" => "country-$i",
            "url" => "/product-category/country-$i/",
            "plans" => $i, "minPriceUsd" => 1.00 + $i];
}
function get_transient($k) { return $GLOBALS["idx"]; }
$GLOBALS["idx"] = $idx;
function get_terms($a) { return [
  (object) ["name" => "India", "slug" => "india"],
  (object) ["name" => "India", "slug" => "india-regional"],
]; }
function get_term_link($t) { return "/product-category/" . $t->slug . "/"; }
require "wp-content/themes/chilly-lean/functions.php";
$pop = chilly_lean_popular_destinations();
assert(substr_count($pop, 'data-dest-name="India"') === 1, "dup India");
assert(str_contains($pop, 'data-dest-plans="38"'), "total plans");
assert(str_contains($pop, 'data-dest-min-price-usd="0.99"'), "least price");
assert(str_contains($pop, 'href="/product-category/india/"'), "plain page");
assert(substr_count($pop, "data-dest-name=") === 8, "max eight");
assert(str_contains($pop, "Show all destinations"), "show all");
assert(str_contains($pop, 'href="/destinations/"'), "full list link");
assert(!str_contains($pop, "chilly-dest-filter"), "no home controls");
$all = chilly_lean_destinations();
assert(substr_count($all, 'data-dest-name="India"') === 1, "all dedup");
assert(str_contains($all, 'data-destination-sort-filter="live"'), "controls");
// WordPress passes shortcode attributes as an array; the
// registered callbacks must accept them without a TypeError.
$cb = $GLOBALS["shortcodes"]["chilly_destinations"] ?? null;
assert($cb === "chilly_lean_destinations_shortcode", "wrapper");
$via = $cb(["foo" => "bar"], "", "chilly_destinations");
assert(str_contains($via, "data-all-destinations"), "attrs ok");
$pop_cb = $GLOBALS["shortcodes"]
  ["chilly_popular_destinations"] ?? null;
$via_pop = $pop_cb(["foo" => "bar"], "",
  "chilly_popular_destinations");
assert(str_contains($via_pop, "data-popular-destinations"),
  "popular attrs ok");
echo "render OK";
'''
        out = subprocess.run(
            [php, "-d", "zend.assertions=1", "-d",
             "assert.exception=1", "-r", code],
            cwd=R, capture_output=True, text=True)
        self.assertEqual(out.returncode, 0, out.stderr + out.stdout)
        self.assertIn("render OK", out.stdout)
        self.assertIn("'destinations' !== $path", FN)
        self.assertIn("data-all-destinations", FN)
        self.assertNotIn(
            "add_shortcode( 'chilly_destinations', "
            "'chilly_lean_destinations' )", FN)
    def test_destination_plan_cards_simple(self):
        self.assertIn('class="chilly-plan-details"', FN)
        self.assertIn("'Plan details'", FN)
        self.assertIn("chilly_lean_fine_print( (int) $product->ID )",
                      FN)
        # Full fine print still rides to cart and product page.
        self.assertIn("data-fine-print", FN)
        self.assertIn("chilly_lean_product_fine_print", FN)
        for needle in (".chilly-plan-form{grid-template-columns:1fr",
                       "@media (min-width:760px)",
                       ".chilly-plan-form{grid-template-columns:"
                       "repeat(2,1fr)}",
                       ".chilly-plan-details summary{min-height:44px"):
            self.assertIn(needle, CSS)
    def test_floating_stacked_adaptive_spacing(self):
        self.assertIn(".chilly-ai{position:fixed;right:12px;"
                      "bottom:72px;", BOT)
        # Open panel anchors to the container's right edge,
        # never left:0 past the viewport (reviewer repair).
        self.assertIn(".chilly-ai-panel{position:absolute;"
                      "right:0;bottom:56px;", BOT)
        self.assertNotIn(".chilly-ai-panel{position:absolute;"
                         "left:0;", BOT)
        self.assertIn(".chilly-chat{right:12px;bottom:12px", CSS)
        self.assertIn(".chilly-footer{padding-bottom:150px", CSS)
        self.assertIn("scroll-padding-bottom:150px", CSS)
        for needle in ("@media (min-width:641px) and "
                       "(max-width:1024px)",
                       "repeat(2,1fr)", "@media (max-width:640px)",
                       ".chilly-dest-controls{grid-template-columns:"
                       "1fr;gap:12px}",
                       ".chilly-popular .chilly-dest-list"
                       "{grid-template-columns:repeat(4,1fr)"):
            self.assertIn(needle, CSS)
    def test_qa_mirror_home_101_clauses(self):
        for needle in ('rec("mirror-home-101"', "popularUnique",
                       "showAll", "footerLast", "askHelpStacked",
                       "searchClear", "afterFooterProductLinks",
                       "mirror-home-101.png", "askPanelVisible",
                       "askPanelWithinViewport", "sectionOrderOk",
                       "Connected in three steps",
                       "destination-plans-101.png",
                       'await go("/destinations/")',
                       "data-destination-sort-filter-live",
                       ".chilly-plan-details summary"):
            self.assertIn(needle, QA)
        self.assertIn("home.dest <= 8 && home.plans === 0", QA)
        self.assertNotIn('page.click(".chilly-plan-grid', QA)
    def test_versions_bumped_old_tests_moved(self):
        self.assertIn("Version: 2.9.4", CSS)
        self.assertIn(" * Version: 0.1.5", BOT)
        self.assertIn("define( 'CHILLY_CHATBOT_VERSION', '0.1.5' )",
                      BOT)
        for old in ("test_story94_coupon_dry_run.py",
                    "test_story96_footer_logo_dom.py",
                    "test_story98_mobile_header.py"):
            self.assertIn("2.9.4", (R / "tests" / old).read_text())
        for old in ("test_story95_chatbot_qa_repair.py",
                    "test_story100_chatbot_confirm_visible.py"):
            self.assertIn("0.1.5", (R / "tests" / old).read_text())
        self.assertIn("Story ask: does Story 101", STORY)
        acdsp = STORY[STORY.index("## Ask Check Decide Save Pick"):]
        self.assertNotRegex(acdsp, r"<[a-z/][^>]*>")
        self.assertIn("first-pass checklist from story 93",
                      STORY.lower())
    def test_def062_recorded(self):
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-062")
        self.assertEqual(ids[i - 1], "DEF-061")
        self.assertIn("mirror-home-101",
                      DEFECTS["defects"][i]["marker"])
        self.assertEqual(
            DEFECTS["defects"][i]["test"],
            "tests/test_story101_saily_mirror_homepage.py")
if __name__ == "__main__":
    unittest.main()
