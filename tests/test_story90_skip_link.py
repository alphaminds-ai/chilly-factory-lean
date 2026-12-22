"""Story 90: duplicate skip link repair, native only (DEF-051)."""
import json, pathlib, re, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
CSS = (T / "style.css").read_text()
HEADER = (T / "parts/header.html").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-90-accessibility-skip-link.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story90(unittest.TestCase):
    def test_native_skip_link_only(self):
        self.assertNotIn("chilly-skip-link", HEADER)
        self.assertNotIn(".chilly-skip-link", CSS)
        self.assertNotIn("Skip to main content", HEADER)
        self.assertIn("DEF-051", STORY)
        self.assertIn("Story 90", STORY)
    def test_native_skip_focus_visible(self):
        block = re.search(r"#wp-skip-link:focus\{([^}]*)\}", CSS)
        self.assertIsNotNone(block)
        body = block.group(1)
        for needle in ("min-height:48px", "top:12px", "clip:auto",
                       "outline:3px solid var(--chilly-focus)"):
            self.assertIn(needle, body)
        self.assertIn(":root{--chilly-focus:#101418}", CSS)
        self.assertIn(':root[data-theme="dark"]{--chilly-focus:#FFD02E}', CSS)
    def test_qa_asserts_native_skip(self):
        self.assertIn('document.querySelector("a#wp-skip-link")', QA)
        self.assertIn('skipHref: skip ? skip.getAttribute("href") : ""', QA)
        self.assertIn("a11y89.skipCount === 1 && a11y89.duplicateSkip === 0", QA)
        self.assertIn('a11y89.skipHref === "#chilly-main"', QA)
        self.assertIn('a11y89.skipOutline === "solid/3px"', QA)
        self.assertIn("a11y89.skipFirst && a11y89.skipVisible", QA)
        self.assertIn("a11y89.mainFocused", QA)
        self.assertIn('a11y89.hash === "#chilly-main"', QA)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-051")
        self.assertEqual(ids[i - 1], "DEF-050")
        self.assertIn("accessibility-89", DEFECTS["defects"][i]["marker"])
        self.assertEqual(DEFECTS["defects"][i]["test"],
                         "tests/test_story90_skip_link.py")
if __name__ == "__main__":
    unittest.main()
