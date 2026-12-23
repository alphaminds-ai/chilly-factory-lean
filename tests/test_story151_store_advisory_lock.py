"""Story 151: store save advisory lock."""
import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
class Story151(unittest.TestCase):
    def test_advisory_lock(self):
        self.assertIn("GET_LOCK(%s, 0)", PHP)
        self.assertIn("RELEASE_LOCK(%s)", PHP)
        self.assertNotIn("chilly_store_lock_", PHP)
if __name__ == "__main__":
    unittest.main()
