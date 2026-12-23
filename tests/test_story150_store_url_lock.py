"""Story 150: store URL and lock cache repair."""
import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
class Story150(unittest.TestCase):
    def test_canonical_url_and_lock_cache(self):
        # Lock half superseded by Story 151 advisory lock.
        self.assertIn("/store/?chilly_store=", PHP)
        self.assertIn("GET_LOCK(%s, 0)", PHP)
        self.assertIn("wp_cache_delete( 'notoptions', 'options' )", PHP)
        self.assertIn("RELEASE_LOCK(%s)", PHP)
if __name__ == "__main__":
    unittest.main()
