"""Story 96: footer logo DOM repair (DEF-057).

QA 51016674186 counted logoMarkCount 1 in all 4 views while
curl returned 2 marks. The header mark was deleted in the
browser by applyLanguage(): its header-anchor selector matched
a.chilly-logo and the textContent rewrite destroyed the mark
and dot child spans. The surviving mark was the footer mark.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
JS = (T / "assets/search-header.js").read_text()
CSS = (T / "style.css").read_text()
HEADER = (T / "parts/header.html").read_text()
FOOTER = (T / "parts/footer.html").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-96-footer-logo-dom.md").read_text()
OLD94 = (R / "tests/test_story94_coupon_dry_run.py").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story96(unittest.TestCase):
    def test_language_rewrite_cannot_destroy_logo_mark(self):
        self.assertIn("DEF-057", STORY)
        self.assertIn("51016674186", STORY)
        # Both marks stay server rendered, one per template part.
        self.assertEqual(HEADER.count('class="chilly-logo-mark"'), 1)
        self.assertEqual(FOOTER.count('class="chilly-logo-mark"'), 1)
        # The translation selector excludes the logo anchor.
        self.assertIn(
            ".chilly-header a:not(.chilly-cart-link):not(.chilly-logo)",
            JS)
        self.assertNotIn(
            '".chilly-header a:not(.chilly-cart-link),', JS)
        # Defence in depth: the rewrite skips elements with child
        # markup, and the guard runs before any textContent write.
        apply_lang = JS[JS.index("function applyLanguage()"):]
        apply_lang = apply_lang[:apply_lang.index("function destinations()")]
        self.assertIn("if (el.children.length) return;", apply_lang)
        self.assertLess(apply_lang.index("el.children.length"),
                        apply_lang.index("el.textContent ="))
        # No QA wait or scroll masks a missing mark.
        logo_block = QA[QA.index("const marks ="):
                        QA.index("const footers =")]
        self.assertNotIn("scrollIntoView", logo_block)
        self.assertNotIn("waitForSelector", logo_block)
    def test_translation_still_covers_text_links(self):
        for needle in ('"Destinations"', '"How it works"',
                       '"Help centre"', '"Get eSIM"',
                       ".chilly-hero h1", ".chilly-eyebrow",
                       ".chilly-chip", ".chilly-cta h2",
                       "applyCurrency(); applyLanguage();"):
            self.assertIn(needle, JS)
    def test_nav_label_spans_translated_qa_requires_both(self):
        # Reviewer FAIL 7945112722: wp:navigation-link blocks render
        # anchors wrapping span.wp-block-navigation-item__label, so
        # the child-markup guard skips the nav anchors. The label
        # span itself must be selected (it is text-only) or
        # Destinations / How it works / Help centre stay English.
        for label in ('"label":"Destinations"',
                      '"label":"How it works"',
                      '"label":"Help centre"'):
            self.assertIn(label, HEADER)
        self.assertIn(
            '".chilly-header a:not(.chilly-cart-link)'
            ':not(.chilly-logo), '
            '.chilly-header .wp-block-navigation-item__label,',
            JS)
        # Guard and logo exclusion stay, so logo spans are safe.
        self.assertIn("if (el.children.length) return;", JS)
        # QA language-switch requires a nav translation AND the
        # Get eSIM button translation, not either/or, both before
        # and after reload; Obtener alone must not pass it.
        # Story 98 (reviewer FAIL 7945998352): langSnapshot/langOk
        # rewrite opens the collapsed mobile menu, so Destinos is
        # required in the after-open text with the nav visibly
        # rendered, and langOk must pass both snapshots.
        self.assertIn(
            "/Obtener/.test(l.text) && "
            "/Destinos/.test(l.textAfter)", QA)
        self.assertIn("/Destinos/.test(l.textAfter)", QA)
        self.assertIn("/Obtener/.test(l.text)", QA)
        self.assertIn("l.navVisible === true", QA)
        self.assertIn(
            "(view.width > 640 || (l.menuOpened === true && "
            "l.menuOpen === true))", QA)
        self.assertIn("langOk(lang1) && langOk(lang2)", QA)
        self.assertNotIn("/Destinos|Obtener/", QA)
    def test_qa_counts_header_and_footer_marks(self):
        self.assertIn("out.logoMarkCount = marks.length", QA)
        self.assertIn(
            'out.headerMarkCount = document.querySelectorAll('
            '"header .chilly-logo-mark").length', QA)
        self.assertIn(
            'out.footerMarkCount = document.querySelectorAll('
            '"footer .chilly-logo-mark").length', QA)
        self.assertIn("a11y89.headerMarkCount >= 1", QA)
        self.assertIn("a11y89.footerMarkCount >= 1", QA)
        self.assertIn("a11y89.logoMarkVisible === true", QA)
        self.assertIn("a11y89.footerOutsideMain === true", QA)
        self.assertIn("JSON.stringify(a11y89).slice(0, 1000)", QA)
        # Console record shows the full detail, not 200 chars.
        self.assertIn("String(detail).slice(0, 1200)", QA)
        self.assertNotIn("String(detail).slice(0, 200)", QA)
    def test_theme_version_bumped_old_test_moved(self):
        self.assertIn("Version: 2.4.2", CSS)
        self.assertIn('self.assertIn("Version: 2.4.2", CSS)', OLD94)
        self.assertNotIn("Version: 2.4.0", OLD94)
        self.assertIn("Story ask: does Story 96", STORY)
        acdsp = STORY[STORY.index("## Ask Check Decide Save Pick"):]
        self.assertNotRegex(acdsp, r"<[a-z/][^>]*>")
        self.assertIn("first-pass checklist from story 93", STORY.lower())
    def test_def057_recorded(self):
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-057")
        self.assertEqual(ids[i - 1], "DEF-056")
        self.assertIn("accessibility-89", DEFECTS["defects"][i]["marker"])
        self.assertIn("logoMarkCount", DEFECTS["defects"][i]["name"])
        self.assertEqual(DEFECTS["defects"][i]["test"],
                         "tests/test_story96_footer_logo_dom.py")
if __name__ == "__main__":
    unittest.main()
