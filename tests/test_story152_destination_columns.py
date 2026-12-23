"""Story 152 (DEF-095): destination columns desktop mode."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
CSS = (R / "wp-content/themes/chilly-vanilla/assets/components.css").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-152-destination-columns.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story152(unittest.TestCase):
    def test_columns_and_gate(self):
        self.assertNotIn("pointer: coarse", CSS)
        self.assertIn("@media (max-width: 768px) {\n  .chilly-dest-list { grid-template-columns: repeat(2, 1fr); }", CSS)
        self.assertIn("dest-columns-152", QA)
        for w in ("390", "768", "980", "1024", "1440"):
            self.assertIn(w, QA)
        self.assertIn("DEF-095", STORY)
        self.assertTrue(any(d["id"] == "DEF-095" for d in DEFECTS["defects"]))
if __name__ == "__main__":
    unittest.main()
