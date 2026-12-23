"""Story 144 (DEF-091): empty auth vars do not block guest."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
STORY = (R / "stories/STORY-144-cache-auth-empty.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story144(unittest.TestCase):
    def test_nonempty_auth_only(self):
        self.assertIn("chilly_server_header_present", PHP)
        self.assertNotIn("isset( $_SERVER['HTTP_AUTHORIZATION'] )", PHP)
        self.assertIn("DEF-091", STORY)
        self.assertTrue(any(d["id"] == "DEF-091" for d in DEFECTS["defects"]))
if __name__ == "__main__":
    unittest.main()
