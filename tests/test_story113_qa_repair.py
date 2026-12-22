"""Story 113: QA repair flags and plan cards (DEF-073)."""
import json,pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
FN=(R/"wp-content/themes/chilly-lean/functions.php").read_text()
CSS=(R/"wp-content/themes/chilly-lean/style.css").read_text()
DEFECTS=json.loads((R/"policy/defects.json").read_text())
class Story113(unittest.TestCase):
    def test_flag_aliases_and_index(self):
        for alias in ("'united states' => 'US'","'cote d ivoire' => 'CI'",
                      "'curacao' => 'CW'","'saint barthelemy' => 'BL'"):
            self.assertIn(alias,FN)
        self.assertIn(r"/\p{Mn}+/u",FN)
        self.assertIn("chilly_destination_index_v3",FN)
        self.assertNotIn("chilly_destination_index_v2",FN)
        ids=[d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids[ids.index("DEF-073")-1],"DEF-072")
    def test_plan_card_height_and_mobile_price(self):
        self.assertNotIn("gap:14px;height:100%",CSS)
        self.assertIn("Version: 2.9.1",CSS)
        self.assertGreaterEqual(CSS.count(".chilly-plan-price-wrap{grid-column:3;text-align:right}"),2)
if __name__=="__main__": unittest.main()
