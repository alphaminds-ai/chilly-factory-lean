"""Story 114: Ask Help stack and tablet header (DEF-074)."""
import json,pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
CSS=(R/"wp-content/themes/chilly-lean/style.css").read_text()
BOT=(R/"wp-content/plugins/chilly-chatbot/chilly-chatbot.php").read_text()
DEFECTS=json.loads((R/"policy/defects.json").read_text())
class Story114(unittest.TestCase):
    def test_ask_help_stack(self):
        self.assertIn(".chilly-chat{bottom:12px;right:12px;z-index:9990}",CSS)
        self.assertNotIn(".chilly-chat{bottom:88px}",CSS)
        self.assertNotIn("bottom:84px",CSS)
        self.assertIn(".chilly-ai{position:fixed;right:12px;bottom:72px",BOT)
        ids=[d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids[ids.index("DEF-074")-1],"DEF-073")
    def test_tablet_header_order(self):
        self.assertIn("@media (min-width:641px) and (max-width:1024px)",CSS)
        self.assertIn("Version: 2.9.4",CSS)
if __name__=="__main__": unittest.main()
