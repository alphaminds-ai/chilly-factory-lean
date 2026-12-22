"""Story 91: accessibility-89 logo mark repair (DEF-052)."""
import json, pathlib, re, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
CSS = (T / "style.css").read_text()
HEADER = (T / "parts/header.html").read_text()
FOOTER = (T / "parts/footer.html").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-91-logo-mark.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story91(unittest.TestCase):
    def test_logo_mark_explicit_visible(self):
        self.assertIn("DEF-052", STORY)
        self.assertIn("Story 91", STORY)
        self.assertEqual(HEADER.count('class="chilly-logo-mark"'), 1)
        self.assertEqual(FOOTER.count('class="chilly-logo-mark"'), 1)
        block = re.search(
            r"\.chilly-logo>span\.chilly-logo-mark\{([^}]*)\}", CSS)
        self.assertIsNotNone(block)
        body = block.group(1)
        for needle in ("display:inline-flex", "width:38px",
                       "height:38px", "border-radius:11px",
                       "background-color:var(--chilly-yellow)", "color:var(--chilly-ink)"):
            self.assertIn(needle, body)
        # Restated last: after the base mark rule and Story 89 block.
        self.assertGreater(CSS.rindex(".chilly-logo>span.chilly-logo-mark"),
                           CSS.rindex(".chilly-footer-grid h2"))
        self.assertIn(
            "@media (max-width:640px){.chilly-logo>span.chilly-logo-mark"
            "{width:34px;height:34px}}", CSS)
    def test_logo_dot_contrast_both_themes(self):
        self.assertIn(
            ".chilly-logo>span:not(.chilly-logo-mark){color:var(--chilly-logo-accent)}", CSS)
        self.assertIn(
            ':root[data-theme="dark"] '
            ".chilly-logo>span:not(.chilly-logo-mark){color:var(--chilly-yellow)}", CSS)
        self.assertIn(
            "@media (prefers-color-scheme:dark)"
            "{:root:not([data-theme=\"light\"]) "
            ".chilly-logo>span:not(.chilly-logo-mark){color:var(--chilly-yellow)}}", CSS)
        self.assertNotIn(".chilly-logo span{", CSS)
        self.assertNotIn('.chilly-logo-mark{color:#FFD02E}', CSS)
    def test_qa_full_detail_not_weakened(self):
        self.assertIn("a11y89.logoMarkVisible === true", QA)
        self.assertIn("a11y89.footerOutsideMain === true", QA)
        self.assertIn("a11y89.overflow <= 1", QA)
        self.assertIn("a11y89.theme === view.scheme", QA)
        self.assertIn("JSON.stringify(a11y89).slice(0, 1000)", QA)
        self.assertIn("detail: String(detail).slice(0, 1200)", QA)
        self.assertNotIn("JSON.stringify(a11y89).slice(0, 380)", QA)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-052")
        self.assertEqual(ids[i - 1], "DEF-051")
        self.assertIn("accessibility-89", DEFECTS["defects"][i]["marker"])
        self.assertEqual(DEFECTS["defects"][i]["test"],
                         "tests/test_story91_logo_mark.py")
if __name__ == "__main__":
    unittest.main()
