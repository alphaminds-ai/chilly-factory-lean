"""Story 115: plan card markup (DEF-075)."""
import json,pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
FN=(R/"wp-content/themes/chilly-lean/functions.php").read_text()
CSS=(R/"wp-content/themes/chilly-lean/style.css").read_text()
DEFECTS=json.loads((R/"policy/defects.json").read_text())
class Story115(unittest.TestCase):
    def test_plan_markup_divs(self):
        self.assertIn('<div class="chilly-plan-main">',FN)
        self.assertIn('<div class="chilly-plan-price-wrap">',FN)
        self.assertNotIn('<span class="chilly-plan-main">',FN)
        self.assertNotIn('<span class="chilly-plan-price-wrap">',FN)
        self.assertIn("Version: 2.9.3",CSS)
        ids=[d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids[ids.index("DEF-075")-1],"DEF-074")
if __name__=="__main__": unittest.main()
