"""Story 108: smoke background mirror (DEF-069)."""
import json,pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
SMOKE=(R/"scripts/staging_smoke.mjs").read_text()
BASE=json.loads((R/"design/visual-baseline.json").read_text())
STORY=(R/"stories/STORY-108-smoke-bg.md").read_text()
DEFECTS=json.loads((R/"policy/defects.json").read_text())
class Story108(unittest.TestCase):
    def test_smoke_colours_exact(self):
        self.assertIn('wantBody = wantTheme === "dark" ? "rgb(11, 15, 20)" : "rgb(241, 245, 249)"',SMOKE)
        self.assertIn('wantCard = wantTheme === "dark" ? "rgb(28, 37, 49)" : "rgb(255, 255, 255)"',SMOKE)
    def test_baseline_v3(self):
        self.assertEqual(BASE["version"],3)
        self.assertEqual(BASE["views"]["desktop-light"]["bodyBg"],"rgb(241, 245, 249)")
        self.assertEqual(BASE["views"]["desktop-dark"]["bodyBg"],"rgb(11, 15, 20)")
        self.assertEqual(BASE["views"]["desktop-dark"]["cardBg"],"rgb(28, 37, 49)")
        self.assertIn("DEF-069",STORY)
        ids=[d["id"] for d in DEFECTS["defects"]]
        i=ids.index("DEF-069"); self.assertEqual(ids[i-1],"DEF-068")
        self.assertIn("smoke bodyBg",DEFECTS["defects"][i]["marker"])
if __name__=="__main__": unittest.main()
