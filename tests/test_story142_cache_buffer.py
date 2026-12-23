"""Story 142 (DEF-089): buffer must hold to shutdown."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
SMOKE = (R / "scripts/staging_smoke.mjs").read_text()
STORY = (R / "stories/STORY-142-cache-buffer.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story142(unittest.TestCase):
    def test_buffer_holds_and_diagnostic(self):
        self.assertIn("ob_start( null, 0 )", PHP)
        self.assertNotIn("\t\tob_start();", PHP)
        self.assertIn("X-Chilly-Cache: public", PHP)
        self.assertIn("X-Chilly-Cache: veto", PHP)
        self.assertIn("firstResponse", SMOKE)
        self.assertIn("DEF-089", STORY)
        self.assertTrue(any(d["id"] == "DEF-089" for d in DEFECTS["defects"]))
if __name__ == "__main__":
    unittest.main()
