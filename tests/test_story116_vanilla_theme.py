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
        # Smoke asserts vanilla marker, destinations and India.
        self.assertIn('theme !== "chilly-vanilla"', SMOKE)
        self.assertIn("/product-category/india/", SMOKE)
        self.assertIn("India smoke", SMOKE)
        self.assertIn(
            'data-chilly-theme="chilly-vanilla"',
            (T / "functions.php").read_text(),
        )


if __name__ == "__main__":
    unittest.main()
