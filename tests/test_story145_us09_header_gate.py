"""Story 145 (DEF-092): US-09 header gate."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
CSS = (R / "wp-content/themes/chilly-vanilla/assets/components.css").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-145-us09-header-gate.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story145(unittest.TestCase):
    def test_gate_and_css(self):
        self.assertIn("header-us09-145", QA)
        self.assertIn(".chilly-header .chilly-login-link, .chilly-header .chilly-cart-link { min-width: 44px; min-height: 44px;", CSS)
        self.assertIn("DEF-092", STORY)
        self.assertTrue(any(d["id"] == "DEF-092" for d in DEFECTS["defects"]))
if __name__ == "__main__":
    unittest.main()
