"""Story 89: accessibility audit fixes (DEF-050)."""
import json, pathlib, re, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
CSS = (T / "style.css").read_text()
HEADER = (T / "parts/header.html").read_text()
FOOTER = (T / "parts/footer.html").read_text()
CHAT = (T / "assets/chatbot.js").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-89-accessibility.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story89(unittest.TestCase):
    def test_skip_link_and_main_landmark(self):
        # Story 90 (DEF-051): native WordPress skip link only, no
        # duplicate theme link in the header.
        self.assertNotIn("chilly-skip-link", HEADER)
        self.assertNotIn(".chilly-skip-link", CSS)
        self.assertIn("#wp-skip-link:focus{", CSS)
        for name in ("front-page", "index", "page", "single", "404", "taxonomy-product_cat"):
            tpl = (T / f"templates/{name}.html").read_text()
            self.assertEqual(tpl.count('<main id="chilly-main" tabindex="-1">'), 1, name)
            self.assertEqual(tpl.count("</main>"), 1, name)
            self.assertLess(tpl.index("</main>"),
                            tpl.index('"slug":"footer"'), name)
        self.assertIn("DEF-050", STORY)
    def test_focus_visible_both_themes(self):
        self.assertIn(":root{--chilly-focus:#101418}", CSS)
        self.assertIn(':root[data-theme="dark"]{--chilly-focus:#FFD02E}', CSS)
        self.assertIn("select:focus,textarea:focus,[tabindex]:focus-visible", CSS)
        self.assertIn(".chilly-search-pill:focus-within", CSS)
        self.assertIn("outline:3px solid var(--chilly-focus)", CSS)
    def test_chatbot_escape_targets_contrast(self):
        self.assertIn('toggle(false); btn.focus();', CHAT)
        self.assertIn(".chilly-header .wp-block-navigation a{min-height:44px", CSS)
        self.assertIn(".wp-block-details summary{min-height:44px", CSS)
        self.assertIn(".chilly-logo span:not(.chilly-logo-mark){color:var(--chilly-logo-accent)}", CSS)
        self.assertIn(':root[data-theme="dark"] .chilly-logo span:not(.chilly-logo-mark){color:var(--chilly-yellow)}', CSS)
        self.assertIn('@media (prefers-color-scheme:dark){:root:not([data-theme="light"]) .chilly-logo span:not(.chilly-logo-mark){color:var(--chilly-yellow)}}', CSS)
        self.assertNotIn(".chilly-logo span{", CSS)
        mark = re.search(r"\.chilly-logo-mark\{[^}]*background:var\(--chilly-yellow\);\s*color:var\(--chilly-ink\)", CSS)
        self.assertIsNotNone(mark)
        yellow = re.search(r"--chilly-yellow:(#[0-9A-Fa-f]{6})", CSS).group(1)
        ink = re.search(r"--chilly-ink:(#[0-9A-Fa-f]{6})", CSS).group(1)
        self.assertNotEqual(ink.lower(), yellow.lower())
        self.assertNotIn('.chilly-logo-mark{color:var(--chilly-yellow)}', CSS)
        index = (T / "templates/index.html").read_text()
        # Story 101 (DEF-062): footer is last; the raw wp:query
        # product list below the footer is gone.
        self.assertLess(index.index("chilly-lean/why-cta"),
                        index.index("chilly-lean/questions"))
        self.assertLess(index.index("chilly-lean/questions"),
                        index.index('"slug":"footer"'))
        self.assertNotIn("<!-- wp:query -->", index)
    def test_heading_order_and_labels(self):
        self.assertNotIn("<h3>", FOOTER)
        self.assertEqual(FOOTER.count("<h2>"), 4)
        self.assertIn(".chilly-footer-grid h2{margin:0;font-size:1rem}", CSS)
        self.assertIn('class="chilly-cart-count" aria-live="polite"', HEADER)
        for label in ('aria-label="Language"', 'aria-label="Currency"',
                      'aria-label="Switch to dark mode"', 'aria-pressed="false"'):
            self.assertIn(label, HEADER)
        self.assertIn('rec("accessibility-89"', QA)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-050")
        self.assertEqual(ids[i - 1], "DEF-049")
        self.assertIn("accessibility-89", DEFECTS["defects"][i]["marker"])
if __name__ == "__main__":
    unittest.main()
