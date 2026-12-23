"""Story 126 (DEF-084): Sohail phone screenshots 2026-12-23.

Header menus and hamburger removed; keep Login, Cart (card read
as cart), dark/light, language, currency. Mobile destination
cards one full-width column, one after the other.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
V = R / "wp-content/themes/chilly-vanilla"
HEADER = (V / "parts/header.html").read_text()
CSS = (V / "assets/components.css").read_text()
LOCALE = (V / "assets/locale.js").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
SMOKE = (R / "scripts/staging_smoke.mjs").read_text()
DESIGN = (R / "DESIGN.md").read_text()
STORY = (R / "stories/STORY-126-header-phone.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story126(unittest.TestCase):
    def test_header_only_kept_controls(self):
        for banned in ("wp:navigation", "navigation-link", "Get eSIM",
                       "Destinations", "How it works", "Help centre",
                       "Compatibility", "chilly-drawer"):
            self.assertNotIn(banned, HEADER)
        for kept in ("chilly-login-link", "/login/", "chilly_cart_link",
                     "chilly_theme_toggle", "chilly_locale_controls"):
            self.assertIn(kept, HEADER)
        self.assertLess(HEADER.index("chilly-login-link"),
                        HEADER.index("chilly_cart_link"))
        self.assertLess(HEADER.index("chilly_cart_link"),
                        HEADER.index("chilly_theme_toggle"))
        self.assertLess(HEADER.index("chilly_theme_toggle"),
                        HEADER.index("chilly_locale_controls"))
    def test_css_hides_override_menu_and_phone_one_column(self):
        block = CSS[CSS.index("Story 126 (DEF-084)"):]
        for needle in (".chilly-header .wp-block-navigation,",
                       "responsive-container-open",
                       ".chilly-header .chilly-get-esim",
                       "display: none !important",
                       ".chilly-dest-name { overflow-wrap: normal; word-break: normal;",
                       ".chilly-dest-list { grid-template-columns: 1fr;",
                       "body:has([data-all-destinations]) .chilly-ai-btn"):
            self.assertIn(needle, block)
        self.assertNotIn("drawer", LOCALE)
        self.assertNotIn("Destinos", LOCALE)
    def test_gate_fails_menu_two_columns_overlap(self):
        for needle in ('"header-126-no-menu"', '"header-controls-126"',
                       '"dest-cards-126-phone-one-column"',
                       "dd.navVisible === 0", "dd.hamburgerVisible === 0",
                       "dd.getVisible === 0", "dest126.cols === 1",
                       "r.nameW >= 180", "r.metaH <= 48",
                       "!dest126.floatOverlap", "header-126"):
            self.assertIn(needle, QA + SMOKE)
    def test_unified_login_no_account_type(self):
        php = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
        self.assertNotIn("login_role", php)
        self.assertNotIn("Account type", php)
        self.assertNotIn("Social login coming soon", php)
        self.assertIn("Get code", php)
        self.assertIn("'role' => 'customer'", php)
        self.assertIn("chilly_login_email_cookie", php)
        self.assertIn('"login-unified-126"', QA)
        self.assertIn("login.emails === 1", QA)
    def test_design_story_defect_saved(self):
        self.assertIn("No navigation menu", DESIGN)
        self.assertIn("one full-width destination", DESIGN)
        self.assertIn("DEF-084", STORY)
        self.assertTrue(any(d["id"] == "DEF-084" for d in DEFECTS["defects"]))
if __name__ == "__main__":
    unittest.main()
