"""Story 85: visual defects from E2E screenshots (DEF-046)."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
THEME = (R / "wp-content/themes/chilly-lean/functions.php").read_text()
CSS = (R / "wp-content/themes/chilly-lean/style.css").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-85-visual-defects.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())

class Story85(unittest.TestCase):
    def test_eyebrow_contrast(self):
        self.assertIn(".chilly-hero-card>p.chilly-eyebrow{color:var(--chilly-yellow)}", CSS)
    def test_fine_print_no_duplicate_label(self):
        self.assertIn("stripos( $val, $name . ':' )", THEME)
        self.assertIn("not provided by supplier", THEME)
    def test_label_only_value_guarded(self):
        self.assertIn("'' !== $stripped ? $stripped", THEME)
    def test_single_cart_panel(self):
        self.assertIn("one cart/checkout panel only", THEME)
        self.assertNotIn("return $panel . '</section>' . $content;", THEME)
    def test_qa_visual_defects_clause(self):
        self.assertIn('rec("visual-defects-85"', QA)
        clause = QA.split("STORY 85")[1].split("STORY 65")[0]
        self.assertIn("chilly-eyebrow", clause)
        self.assertIn("Fair use: Fair use", clause)
        self.assertIn("DEF-046", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-046")
        self.assertEqual(ids[i - 1], "DEF-045")
        self.assertIn("visual-defects-85", DEFECTS["defects"][i]["marker"])
if __name__ == "__main__":
    unittest.main()
