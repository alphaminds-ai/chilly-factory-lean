"""Story 139 (DEF-087): QA 51291584434 590 pass 4 fail."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
CSS = (R / "wp-content/themes/chilly-vanilla/assets/components.css").read_text()
STORY = (R / "stories/STORY-139-flag-code-shadow.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story139(unittest.TestCase):
    def test_flag_code_visible_and_shadow_kept(self):
        block = CSS[CSS.index("Story 138 (DEF-086) + Story 139"):]
        self.assertIn(".chilly-flag-code { font-size: 0.5625rem;", block)
        self.assertNotIn(".chilly-flag-code { display: none; }", block)
        self.assertIn("box-shadow: var(--chilly-shadow-card)", CSS)
        self.assertNotIn("box-shadow: none", block)
        self.assertIn("min-height: 56px", block)
    def test_story_defect_saved(self):
        self.assertIn("DEF-087", STORY)
        self.assertTrue(any(d["id"] == "DEF-087" for d in DEFECTS["defects"]))
if __name__ == "__main__":
    unittest.main()
