"""Story 150: store URL and lock cache repair."""
import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
class Story150(unittest.TestCase):
    def test_canonical_url_and_lock_cache(self):
        self.assertIn("/store/?chilly_store=", PHP)
        i = PHP.index("$held    = (string) get_option( $lock")
        self.assertIn("wp_cache_delete( 'notoptions', 'options' )", PHP[max(0,i-300):i])
if __name__ == "__main__":
    unittest.main()
