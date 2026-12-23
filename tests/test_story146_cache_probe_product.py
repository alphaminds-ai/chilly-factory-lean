"""Story 146 (DEF-093): product link from category."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-146-cache-probe-product.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story146(unittest.TestCase):
    def test_product_from_category(self):
        self.assertIn("cat1.body.match", QA)
        self.assertIn("DEF-093", STORY)
        self.assertTrue(any(d["id"] == "DEF-093" for d in DEFECTS["defects"]))
if __name__ == "__main__":
    unittest.main()
