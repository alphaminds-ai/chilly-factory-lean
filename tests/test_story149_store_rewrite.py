"""Story 149: storefront rewrite hard flush."""
import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
class Story149(unittest.TestCase):
    def test_hard_flush(self):
        self.assertIn("flush_rewrite_rules( true )", PHP)
        self.assertIn("'148'", PHP)
        self.assertIn("store=busy", PHP)
if __name__ == "__main__":
    unittest.main()
