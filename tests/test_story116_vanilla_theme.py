"""Story 116: vanilla theme from scratch, old theme parked."""
import json
import pathlib
import re
import unittest

R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-vanilla"
PLUGIN = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
WF = (R / ".github/workflows/staging-deploy.yml").read_text()
SMOKE = (R / "scripts/staging_smoke.mjs").read_text()
CI = (R / ".github/workflows/ci.yml").read_text()
PREVIEW = (R / "scripts/preview_screenshots.mjs").read_text()
PURCHASE_JS = (R / "wp-content/plugins/example-hello-v2/assets/purchase.js").read_text()


class Story116(unittest.TestCase):
    def test_vanilla_theme_files_and_tokens(self):
        for p in [
            "style.css", "theme.json", "functions.php", "README.md",
            "templates/front-page.html", "templates/index.html",
            "templates/page.html", "templates/taxonomy-product_cat.html",
            "templates/archive-product.html", "templates/single-product.html",
            "templates/page-cart.html", "templates/page-checkout.html",
            "templates/404.html", "parts/header.html", "parts/footer.html",
            "patterns/hero-search.php", "patterns/popular-destinations.php",
            "patterns/plan-picker.php", "patterns/how-it-works.php",
            "assets/tokens.css", "assets/components.css",
            "assets/theme-toggle.js", "assets/hero.svg",
            "assets/components.css",
        ]:
            self.assertTrue((T / p).exists(), p)
        self.assertIn("Theme Name: Chilly Vanilla", (T / "style.css").read_text())
        self.assertIn("Version: 1.0.0", (T / "style.css").read_text())
        theme = json.loads((T / "theme.json").read_text())
        self.assertEqual(theme["version"], 3)
        slugs = {c["slug"] for c in theme["settings"]["color"]["palette"]}
        self.assertTrue(
            {"canvas", "surface", "surface-soft", "ink", "muted",
             "line", "accent", "accent-ink"} <= slugs
        )
        self.assertEqual(
            {p["name"] for p in theme["templateParts"]}, {"header", "footer"}
        )
        # Raw colours only in token declarations.
        raw = re.compile(r"#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(")
        for css in T.rglob("*.css"):
            if css.name == "tokens.css":
                continue
            self.assertIsNone(raw.search(css.read_text()), str(css))
        components = (T / "assets/components.css").read_text()
        self.assertIn("var(--chilly-canvas)", components)
        self.assertIn('html[data-theme="dark"]', (T / "assets/tokens.css").read_text())
        # Old theme files stay for rollback.
        self.assertTrue((R / "wp-content/themes/chilly-lean/style.css").exists())
        self.assertTrue((R / "wp-content/themes/chilly-lean/functions.php").exists())

    def test_activation_and_deploy_park_old_theme(self):
        self.assertIn("function chilly_vanilla_activate_theme", PLUGIN)
        self.assertIn("switch_theme( 'chilly-vanilla' )", PLUGIN)
        self.assertIn("wp_get_theme( 'chilly-vanilla' )", PLUGIN)
        # Repair: exact test2 host gate only, once, errors checked,
        # so rollback is never undone by a later request.
        self.assertIn("chilly_catalogue_host_ok()", PLUGIN)
        self.assertIn("'test2.blackbyte.net' === $host", PLUGIN)
        self.assertIn("chilly_vanilla_activation_done_v1", PLUGIN)
        self.assertIn("$theme->errors()", PLUGIN)
        self.assertIn("get_option( 'chilly_vanilla_activation_done_v1' )", PLUGIN)
        self.assertNotIn("switch_theme( 'chilly-lean' )", PLUGIN)
        self.assertIn('"chilly-vanilla"', WF)
        self.assertNotIn('"chilly-lean"', WF)
        self.assertIn("https://test2.blackbyte.net", WF)
        self.assertNotIn("chilly.red", WF.replace("test2.blackbyte.net", ""))

    def test_home_destinations_india_contract(self):
        front = (T / "templates/front-page.html").read_text()
        self.assertIn("chilly-vanilla/hero-search", front)
        self.assertIn("chilly-vanilla/popular-destinations", front)
        self.assertIn(
            "[chilly_popular_destinations]",
            (T / "patterns/popular-destinations.php").read_text(),
        )
        self.assertIn(
            "[chilly_destination]",
            (T / "patterns/plan-picker.php").read_text(),
        )
        for shortcode in [
            "chilly_popular_destinations", "chilly_destinations",
            "chilly_destination", "chilly_destination_search",
            "chilly_plan_fine_print",
        ]:
            self.assertIn(f"add_shortcode( '{shortcode}'", PLUGIN)
        # Truthful toggle, price and details inside the same card.
        self.assertIn("data-plan-filter", PLUGIN)
        self.assertIn("data-plan-type", PLUGIN)
        self.assertIn('<div class="chilly-plan-main">', PLUGIN)
        self.assertIn('<div class="chilly-plan-price-wrap">', PLUGIN)
        self.assertIn("data-popular-destinations", PLUGIN)
        self.assertIn("data-all-destinations", PLUGIN)
        self.assertIn("array_slice( $entries, 0, 8 )", PLUGIN)
        # Repair: purchase flow in destination and single product.
        for hook in ["chilly-plan-form", "chilly-plan-row",
                     "chilly-days-input", "chilly-travellers-input",
                     "chilly-selected-price", "chilly-price-breakdown",
                     "chilly-add-to-cart", "chilly-view-cart",
                     "chilly-checkout-btn", "chilly-single-purchase",
                     "data-dryrun-panel", "chilly-pay-btn",
                     "chilly-cart-count"]:
            self.assertIn(hook, PLUGIN, hook)
            self.assertIn(hook, PURCHASE_JS + PLUGIN, hook)
        self.assertIn("[chilly_plan_purchase]",
                      (T / "templates/single-product.html").read_text())
        self.assertIn("add_shortcode( 'chilly_plan_purchase'", PLUGIN)
        self.assertIn("assets/purchase.js", PLUGIN)
        self.assertIn("'chilly-vanilla' !== get_stylesheet()", PLUGIN)
        self.assertIn("chilly-dryrun-cart", PURCHASE_JS)
        self.assertIn("Added to cart.", PURCHASE_JS)
        # Destination count matches linked page: same-name groups,
        # distinct count, all term ids rendered, no 100 cap.
        self.assertIn("GROUP BY LOWER(TRIM(t.name))", PLUGIN)
        self.assertIn("COUNT(DISTINCT p.ID)", PLUGIN)
        self.assertIn("chilly_vanilla_destination_term_ids( $term )", PLUGIN)
        self.assertIn("'posts_per_page' => -1", PLUGIN)
        self.assertNotIn("'posts_per_page' => 100", PLUGIN.split(
            "function chilly_vanilla_destination()")[1].split(
            "add_shortcode( 'chilly_destination'")[0])
        # DEF-077: no wp:html except the exact pattern shortcode
        # echo shape; wp:shortcode in patterns renders raw.
        import re as _re
        _allowed = ("chilly_destination_search|"
                    "chilly_popular_destinations|chilly_destination")
        for item in list(T.rglob("*.html")) + list(T.rglob("*.php")):
            text = item.read_text()
            if item.parent.name == "patterns":
                text = _re.sub(
                    r"<!-- wp:html --><\?php echo do_shortcode\( "
                    r"'\[(?:" + _allowed + r")\]' \); \?>"
                    r"<!-- /wp:html -->", "", text, count=1)
            self.assertNotIn("wp:html", text, str(item))
        # Screenshot evidence: CI artifact job, labelled sample
        # data, real clicks, mobile/tablet/desktop light/dark.
        self.assertIn("preview-screenshots", CI)
        self.assertIn("upload-artifact", CI)
        self.assertIn("types: [opened, synchronize, reopened, labeled]", CI)
        self.assertIn("Preview sample data", PREVIEW)
        self.assertIn("chilly-add-to-cart", PREVIEW)
        for view in ["mobile", "tablet", "desktop"]:
            self.assertIn(view, PREVIEW)
        # Smoke asserts vanilla marker, destinations and India.
        self.assertIn('theme !== "chilly-vanilla"', SMOKE)
        self.assertIn("/product-category/india/", SMOKE)
        self.assertIn("India smoke", SMOKE)
        self.assertIn("India purchase smoke", SMOKE)
        self.assertIn("Single purchase smoke", SMOKE)
        self.assertIn("data-dest-plans", SMOKE)
        self.assertIn(
            'data-chilly-theme="chilly-vanilla"',
            (T / "functions.php").read_text(),
        )
        # Repair (reviewer FAIL 7960096331): smoke card count must
        # match the rendered class list, not an exact class attr.
        self.assertIn(
            '<li class="chilly-plan-card chilly-plan-row"', PLUGIN)
        smoke_re = re.search(
            r"indiaCards = \(indiaBody\.match\(/(.+?)/g\)", SMOKE)
        self.assertIsNotNone(smoke_re)
        card = '<li class="chilly-plan-card chilly-plan-row" data-plan-type="fixed">'
        self.assertEqual(len(re.findall(smoke_re.group(1), card * 3)), 3)
        # Same set index/page/structured: direct terms only and
        # empty-string _price excluded everywhere.
        self.assertEqual(PLUGIN.count("'include_children' => false"), 2)
        self.assertIn("pm.meta_value <> ''", PLUGIN)
        self.assertEqual(len(re.findall(
            r"'key'\s*=>\s*'_price',\s*'value'\s*=>\s*'',"
            r"\s*'compare'\s*=>\s*'!='", PLUGIN)), 2)


if __name__ == "__main__":
    unittest.main()
