"""Story 143 (DEF-090): decision before buffer flush."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
STORY = (R / "stories/STORY-143-cache-wp-head.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story143(unittest.TestCase):
    def test_wp_head_decision(self):
        self.assertIn("add_action( 'wp_head', 'chilly_public_cache_final_headers', 999 )", PHP)
        self.assertIn("X-Chilly-Cache: candidate", PHP)
        self.assertIn("DEF-090", STORY)
        self.assertTrue(any(d["id"] == "DEF-090" for d in DEFECTS["defects"]))
if __name__ == "__main__":
    unittest.main()
