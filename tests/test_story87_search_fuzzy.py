"""Story 87: search wrong-spelling suggestions (DEF-048)."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
JS = (R / "wp-content/themes/chilly-lean/assets/search-header.js").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-87-search-fuzzy.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story87(unittest.TestCase):
    def test_fuzzy_bounded(self):
        self.assertIn("function editDistance", JS)
        self.assertIn("x.dist <= 2", JS)
        self.assertIn("q.length >= 3", JS)
        self.assertIn("scored.slice(0, 3)", JS)
    def test_suggestion_labelled(self):
        self.assertIn('"Did you mean:"', JS)
        self.assertIn("lastSuggestion", JS)
        self.assertIn("rows.length && !lastSuggestion", JS)
        self.assertIn("prevPrev[j - 2] + 1", JS)
    def test_direct_match_first(self):
        self.assertIn("if (!hit.length", JS)
        self.assertIn("indexOf(q) !== -1", JS)
    def test_no_match_honest(self):
        self.assertIn("No destination matches", QA)
        self.assertIn('rec("search-fuzzy-87"', QA)
        self.assertIn("DEF-048", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-048")
        self.assertEqual(ids[i - 1], "DEF-047")
        self.assertIn("search-fuzzy-87", DEFECTS["defects"][i]["marker"])
if __name__ == "__main__":
    unittest.main()
