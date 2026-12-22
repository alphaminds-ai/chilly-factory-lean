"""Story 109: hero card dark surface (DEF-070)."""
import json,pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
CSS=(R/"wp-content/themes/chilly-lean/style.css").read_text()
STORY=(R/"stories/STORY-109-hero-dark.md").read_text()
DEFECTS=json.loads((R/"policy/defects.json").read_text())
class Story109(unittest.TestCase):
    def test_hero_dark_token(self):
        self.assertEqual(CSS.count("--chilly-hero-card:#1C2531"),2)
        self.assertNotIn("--chilly-hero-card:#171C24",CSS)
        self.assertIn("DEF-070",STORY)
        ids=[d["id"] for d in DEFECTS["defects"]]
        i=ids.index("DEF-070"); self.assertEqual(ids[i-1],"DEF-069")
if __name__=="__main__": unittest.main()
