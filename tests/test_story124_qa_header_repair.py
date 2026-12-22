"""Story 124 (DEF-083): QA 51142606299 226 total, 178 pass, 48 fail."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
V = R / "wp-content/themes/chilly-vanilla"
LOCALE = (V / "assets/locale.js").read_text()
CSS = (V / "assets/components.css").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
SMOKE = (R / "scripts/staging_smoke.mjs").read_text()
STORY = (R / "stories/STORY-124-qa-header-repair.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story124(unittest.TestCase):
    def test_contract_and_defect(self):
        self.assertIn("DEF-083", STORY)
        self.assertIn("51142606299", (R / "tests/test_story124_qa_header_repair.py").read_text())
        self.assertTrue(any(d["id"] == "DEF-083" for d in DEFECTS["defects"]))
    def test_locale_skips_logo_and_translates_label_span(self):
        self.assertIn('a.closest(".chilly-logo")', LOCALE)
        self.assertIn("wp-block-navigation-item__label", LOCALE)
    def test_duplicate_woo_icons_hidden(self):
        self.assertIn(".chilly-header .wp-block-woocommerce-customer-account", CSS)
        self.assertIn(".chilly-header .wc-block-mini-cart { display: none !important; }", CSS)
        self.assertIn("min-width: 44px; min-height: 44px", CSS)
    def test_qa_uses_visible_controls_and_live_index(self):
        for needle in ('".chilly-ai-btn', '".chilly-autocomplete"',
                       "chilly-get-esim:not(.chilly-drawer-get)",
                       "/wp-json/chilly/v1/autocomplete?q=Japan",
                       "/wp-json/wc/store/v1/products?per_page=1",
                       '"header-124"', "alreadyOpen"):
            self.assertIn(needle, QA)
        self.assertIn("responsive-container-open", SMOKE)
        self.assertNotIn("window.chillyDestinations", QA)
        self.assertNotIn('".chilly-search-dropdown"', QA)
if __name__ == "__main__":
    unittest.main()
