"""Story 138 (DEF-086): Sohail 2026-12-23 12:42 phone defect.

Horizontal country names took the whole phone screen as giant
358x84px pill rows. Phone rows stay one after another but
compact; desktop three columns preserved.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
CSS = (R / "wp-content/themes/chilly-vanilla/assets/components.css").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
DESIGN = (R / "DESIGN.md").read_text()
STORY = (R / "stories/STORY-138-compact-phone-destinations.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story138(unittest.TestCase):
    def test_compact_phone_css(self):
        block = CSS[CSS.index("Story 138 (DEF-086)"):]
        for needle in ("@media (max-width: 640px)",
                       ".chilly-dest-list { grid-template-columns: 1fr; gap: 8px;",
                       "padding: 10px 12px", "min-height: 56px",
                       "border-radius: 16px",
                       ".chilly-dest-name { font-size: 1rem;",
                       ".chilly-dest-meta { font-size: 0.8125rem;",
                       ".chilly-bottom-bar { align-items: center;"):
            self.assertIn(needle, block)
    def test_gate_fails_giant_pill_rows(self):
        for needle in ("STORY 138 (DEF-086)",
                       "r.cardH >= 56 && r.cardH <= 72",
                       "r.nameFont <= 17", "r.radius <= 18",
                       "preserve126.popH.every(h => h >= 56 && h <= 72)",
                       "preserve126.barTops",
                       "dest126.cols === 1"):
            self.assertIn(needle, QA)
    def test_design_story_defect_saved(self):
        self.assertIn("no giant horizontal pill cards", DESIGN)
        self.assertIn("DEF-086", STORY)
        self.assertTrue(any(d["id"] == "DEF-086" for d in DEFECTS["defects"]))
if __name__ == "__main__":
    unittest.main()
