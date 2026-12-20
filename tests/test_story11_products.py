import pathlib, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT/"wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
THEME = (ROOT/"wp-content/themes/chilly-lean/functions.php").read_text()
class T(unittest.TestCase):
    def test_fallback_registration_and_seed(self):
        for s in ["register_post_type", "register_taxonomy", "Test plan (staging proof)", "chilly_seed_test_product"]:
            self.assertIn(s, PLUGIN)
    def test_fineprint_meta_derivation(self):
        for s in ["_chilly_speed", "_chilly_hotspot", "_chilly_network", "_chilly_validity", "_chilly_currency"]:
            self.assertIn(s, THEME)
    def test_smoke_asserts_derived(self):
        smoke = (ROOT/"scripts/staging_smoke.mjs").read_text()
        self.assertIn(r"Test plan \(staging proof\)", smoke)
if __name__ == "__main__": unittest.main()
