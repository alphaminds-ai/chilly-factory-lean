"""Story 120 CSS cache (DEF-079)."""
import json,pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
FN=(R/"wp-content/themes/chilly-vanilla/functions.php").read_text()
DEFECTS=json.loads((R/"policy/defects.json").read_text())["defects"]
class Story120(unittest.TestCase):
    def test_asset_version_filemtime(self):
        for f in ("assets/tokens.css","assets/components.css","assets/theme-toggle.js"):
            self.assertIn(f"filemtime( get_theme_file_path( '{f}' ) )",FN)
        by_id={d["id"]:d for d in DEFECTS}
        self.assertEqual(by_id["DEF-079"]["test"],"tests/test_story120_css_cache.py")
if __name__=="__main__": unittest.main()
