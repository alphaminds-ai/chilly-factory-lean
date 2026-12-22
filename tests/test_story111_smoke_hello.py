"""Story 111: smoke hello marker hidden (DEF-072)."""
import json,pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
SMOKE=(R/"scripts/staging_smoke.mjs").read_text()
DEFECTS=json.loads((R/"policy/defects.json").read_text())
class Story111(unittest.TestCase):
    def test_smoke_reads_hidden_marker(self):
        self.assertIn("helloHidden",SMOKE)
        self.assertNotIn("/hello/i.test(text)",SMOKE)
        self.assertLess(SMOKE.index("let text ="),SMOKE.index("/Land connected/"))
        ids=[d["id"] for d in DEFECTS["defects"]]
        i=ids.index("DEF-072"); self.assertEqual(ids[i-1],"DEF-071")
if __name__=="__main__": unittest.main()
