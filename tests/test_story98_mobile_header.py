"""Story 98: mobile header repair (DEF-059).

QA 51022896429 (344/348): mobile light/dark failed
get-esim-aligned (getCentred false) and language-switch
(Destinos missing, Obtener present). The live header also
carries WooCommerce account and mini-cart blocks, so Get
eSIM wrapped below the logo line, and the collapsed native
WordPress navigation hid Destinos behind the Open menu
button QA never opened.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
CSS = (T / "style.css").read_text()
HEADER = (T / "parts/header.html").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-98-mobile-header.md").read_text()
OLD94 = (R / "tests/test_story94_coupon_dry_run.py").read_text()
OLD96 = (R / "tests/test_story96_footer_logo_dom.py").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
MOBILE = CSS[CSS.index("Story 98 (DEF-059)"):]
class Story98(unittest.TestCase):
    def test_mobile_row_one_logo_get_menu(self):
        self.assertIn("DEF-059", STORY)
        self.assertIn("51022896429", STORY)
        # Native collapsed navigation stays in the template.
        self.assertIn('"overlayMenu":"mobile"', HEADER)
        self.assertIn('"label":"Destinations"', HEADER)
        # Row one order: logo, Get eSIM, navigation menu button.
        for needle in (".chilly-logo{order:1;flex:none}",
                       ".chilly-header .wp-block-buttons{order:2;",
                       "margin:0 0 0 auto}",
                       ".chilly-header .wp-block-navigation{order:3;"):
            self.assertIn(needle, MOBILE)
        self.assertLess(MOBILE.index(".chilly-logo{order:1"),
                        MOBILE.index(".wp-block-buttons{order:2"))
        self.assertLess(MOBILE.index(".wp-block-buttons{order:2"),
                        MOBILE.index(".wp-block-navigation{order:3"))
        # Row two: controls, account, mini-cart, theme toggle.
        # Nothing is hidden to make the row fit.
        for needle in (".chilly-header-controls{order:4;",
                       ".wp-block-woocommerce-customer-account{order:5;",
                       ".wc-block-mini-cart{order:6;",
                       ".chilly-theme-toggle{order:7;"):
            self.assertIn(needle, MOBILE)
        # Story 110: only the duplicate mini-cart may be hidden.
        self.assertEqual(MOBILE.count("display:none"), 1)
        self.assertIn(".wc-block-mini-cart{display:none!important}", MOBILE)
    def test_story126_no_menu_header_controls(self):
        # Story 126 superseded Story 98: Sohail removed header
        # menus and hamburger. QA must fail if they return.
        self.assertIn('"header-126-no-menu"', QA)
        self.assertIn("dd.navVisible === 0", QA)
        self.assertIn("dd.hamburgerVisible === 0", QA)
        self.assertIn("dd.getVisible === 0", QA)
        self.assertIn("dd.controlCounts.every(n => n === 1)", QA)
        self.assertIn("/Iniciar sesión/.test(l.text)", QA)
        self.assertIn("/Carrito/.test(l.text)", QA)
        self.assertIn("l.navVisible === false", QA)
        self.assertIn("langOk(lang1) && langOk(lang2)", QA)
    def test_theme_version_bumped_old_tests_moved(self):
        self.assertIn("Version: 2.9.4", CSS)
        self.assertIn('self.assertIn("Version: 2.9.4", CSS)', OLD94)
        self.assertIn('"Version: 2.9.4"', OLD96)
        self.assertNotIn("2.4.1", OLD94)
        self.assertNotIn("2.4.1", OLD96)
        self.assertIn("Story ask: does Story 98", STORY)
        acdsp = STORY[STORY.index("## Ask Check Decide Save Pick"):]
        self.assertNotRegex(acdsp, r"<[a-z/][^>]*>")
        self.assertIn("first-pass checklist from story 93",
                      STORY.lower())
    def test_def059_recorded(self):
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-059")
        # Story 97 may land first with DEF-058; either tail is
        # correct, a gap or a dropped defect is not.
        self.assertIn(ids[i - 1], ("DEF-057", "DEF-058"))
        self.assertIn("get-esim-aligned",
                      DEFECTS["defects"][i]["marker"])
        self.assertIn("language-switch",
                      DEFECTS["defects"][i]["marker"])
        self.assertIn("Destinos", DEFECTS["defects"][i]["name"])
        self.assertEqual(DEFECTS["defects"][i]["test"],
                         "tests/test_story98_mobile_header.py")
if __name__ == "__main__":
    unittest.main()
