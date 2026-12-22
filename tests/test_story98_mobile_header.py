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
    def test_menu_button_accessible_tap_target(self):
        # Native WordPress button, aria-label kept by WordPress;
        # CSS only gives it a 44px target inside the mobile query.
        self.assertIn(
            ".wp-block-navigation__responsive-container-open",
            MOBILE)
        self.assertIn(
            ".wp-block-navigation__responsive-container-close",
            MOBILE)
        self.assertIn("min-width:44px;min-height:44px", MOBILE)
        self.assertIn(".wc-block-customer-account__link", MOBILE)
        self.assertIn(".wc-block-mini-cart__button", MOBILE)
        # QA records the button state and requires it on mobile.
        self.assertIn('menuBtnLabel === "Open menu"', QA)
        self.assertIn("dd.menuBtnVisible", QA)
    def test_qa_opens_menu_requires_destinos_visible(self):
        # QA opens the collapsed menu as a user does, before
        # and after reload, via one shared snapshot helper.
        self.assertIn("const langSnapshot = async () => {", QA)
        self.assertIn(
            '".chilly-header '
            '.wp-block-navigation__responsive-container-open"',
            QA)
        self.assertIn("await openBtn.click();", QA)
        self.assertIn("const lang1 = await langSnapshot();", QA)
        self.assertIn("const lang2 = await langSnapshot();", QA)
        # Menu is closed again so later clauses are not blocked.
        self.assertIn(
            ".wp-block-navigation__responsive-container-close",
            QA)
        # Destinos must be visibly rendered, menu open on
        # mobile, and Obtener must also be present. Hidden
        # text and Obtener alone never pass (Story 96 rule).
        self.assertIn("/Destinos/.test(l.textAfter)", QA)
        self.assertIn("/Obtener/.test(l.text)", QA)
        self.assertIn("l.navVisible === true", QA)
        self.assertIn("l.menuOpened === true", QA)
        self.assertIn("l.menuOpen === true", QA)
        self.assertIn("navVisible: after.navVisible", QA)
        self.assertNotIn("/Destinos|Obtener/", QA)
        # Detail shows the asserted fields, not truncated text.
        self.assertIn("}).slice(0, 1000));", QA)
    def test_qa_get_esim_logo_aligned_rects(self):
        # Existing assertions stay; logo alignment is added.
        self.assertIn("dd.getIn && dd.getCentred && dd.logoAligned",
                      QA)
        self.assertIn("dd.overflow <= 1 && dd.lang && dd.cur", QA)
        self.assertIn("logoAligned:", QA)
        self.assertIn("getCentre:", QA)
        self.assertIn("logoCentre:", QA)
        self.assertIn("headerHeight:", QA)
        self.assertIn("JSON.stringify(dd).slice(0,600)", QA)
    def test_theme_version_bumped_old_tests_moved(self):
        self.assertIn("Version: 2.9.1", CSS)
        self.assertIn('self.assertIn("Version: 2.9.1", CSS)', OLD94)
        self.assertIn('"Version: 2.9.1"', OLD96)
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
