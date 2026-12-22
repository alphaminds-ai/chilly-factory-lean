"""Story 117: no autop on destination (DEF-076)."""
import json,pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
FN=(R/"wp-content/themes/chilly-lean/functions.php").read_text()
CSS=(R/"wp-content/themes/chilly-lean/style.css").read_text()
DEFECTS=json.loads((R/"policy/defects.json").read_text())
class Story117(unittest.TestCase):
    def test_no_autop_filter(self):
        self.assertIn("chilly_lean_destination_no_autop",FN)
        self.assertIn("'core/shortcode' !== ( $block['blockName'] ?? '' )",FN)
        self.assertIn("str_contains( $content, 'chilly-plan-form' )",FN)
        self.assertIn("@param array<string, mixed> $block",FN)
        self.assertIn("add_filter( 'render_block', 'chilly_lean_destination_no_autop', 10, 2 )",FN)
        self.assertIn("Version: 2.9.4",CSS)
        ids=[d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids[ids.index("DEF-076")-1],"DEF-075")
if __name__=="__main__": unittest.main()
