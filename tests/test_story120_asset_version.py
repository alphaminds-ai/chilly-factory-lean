"""Story 120: vanilla asset version follows file change (DEF-079)."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
class Story120(unittest.TestCase):
    def test_asset_version_filemtime(self):
        php = (R / "wp-content/themes/chilly-vanilla/functions.php").read_text()
        self.assertIn("filemtime", php)
        for asset in ("assets/tokens.css", "assets/components.css",
                      "assets/theme-toggle.js"):
            self.assertIn(f"$version( '{asset}' )", php)
        defects = json.loads((R / "policy/defects.json").read_text())["defects"]
        by_id = {d["id"]: d for d in defects}
        self.assertEqual(by_id["DEF-079"]["test"],
                         "tests/test_story120_asset_version.py")
if __name__ == "__main__":
    unittest.main()
