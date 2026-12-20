import json, pathlib, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT/"wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
SMOKE = (ROOT/"scripts/staging_smoke.mjs").read_text()
THEME = (ROOT/"wp-content/themes/chilly-lean/functions.php").read_text()
class T(unittest.TestCase):
    def test_typed_catalogue_engine(self):
        src = ROOT/"wp-content/plugins/example-hello-v2/src/EsimAccessCatalogue.php"
        self.assertTrue(src.exists(), "EsimAccessCatalogue.php missing")
        t = src.read_text()
        for s in ["declare(strict_types=1)", "enum CatalogueState", "EsimPackage",
                  "packageCode", "retailPrice", "selectPerDestination", "duplicate"]:
            self.assertIn(s, t)
        # No hardcoded destinations/prices in engine.
        for bad in ["Spain", "United Arab Emirates", "SoftBank"]:
            self.assertNotIn(bad, t)
    def test_snapshot_is_real_fetched_data(self):
        snap = ROOT/"wp-content/plugins/example-hello-v2/data/esimaccess-catalogue.json"
        self.assertTrue(snap.exists(), "catalogue snapshot missing")
        d = json.loads(snap.read_text())
        self.assertEqual(d["source"], "esimaccess-mcp-packages")
        self.assertGreaterEqual(len(d["packages"]), 500)
        locs = {p["locationCode"] for p in d["packages"]}
        self.assertGreaterEqual(len(locs), 100)
        for p in d["packages"][:50]:
            self.assertTrue(p["packageCode"] and p["retailPrice"] > 0)
            self.assertNotIn("price", p)  # wholesale cost never published
    def test_woo_publish_and_marker(self):
        for s in ["chilly_esimaccess_sync", "WC_Product_Simple", "set_sku",
                  "set_regular_price", "product_cat", "data-catalogue",
                  "ESIMACCESS_ACCESS_CODE", "RT-Signature", "package/list"]:
            self.assertIn(s, PLUGIN)
        self.assertIn("data-catalogue", SMOKE)
        self.assertNotIn("Test plan (staging proof)", SMOKE)
    def test_frontend_derives_live(self):
        self.assertIn("meta_value_num", THEME)
        self.assertIn("_chilly_fup", THEME)
if __name__ == "__main__":
    unittest.main()
