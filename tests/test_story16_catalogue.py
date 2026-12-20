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
        self.assertEqual(len(d["packages"]), d["total_supplier_packages"])
        self.assertGreaterEqual(len(d["packages"]), 3000)
        locs = {p["locationCode"] for p in d["packages"]}
        self.assertGreaterEqual(len(locs), 200)
        for p in d["packages"][:50]:
            self.assertTrue(p["packageCode"] and p["retailPrice"] > 0)
            self.assertNotIn("price", p)  # wholesale cost never published
    def test_woo_publish_and_marker(self):
        for s in ["chilly_esimaccess_sync", "WC_Product_Simple", "set_sku",
                  "set_regular_price", "product_cat", "data-catalogue",
                  "ESIMACCESS_ACCESS_CODE", "RT-Signature", "package/list"]:
            self.assertIn(s, PLUGIN)
        self.assertIn("data-catalogue", SMOKE)
        # Scheduler gate mirrors sync: changed hash / Woo state reschedules.
        self.assertGreaterEqual(PLUGIN.count("state['hash']"), 2)
        self.assertGreaterEqual(PLUGIN.count("state['woo']"), 2)
        self.assertNotIn("Test plan (staging proof)", SMOKE)
    def test_frontend_derives_live(self):
        self.assertIn("meta_value_num", THEME)
        self.assertIn("_chilly_fup", THEME)
if __name__ == "__main__":
    unittest.main()
import shutil, subprocess
class Behaviour(unittest.TestCase):
    def test_engine_behaviour(self):
        php = shutil.which("php") or str(pathlib.Path.home()/"workspace/tools/bin/php")
        code = r'''
require "wp-content/plugins/example-hello-v2/src/EsimAccessCatalogue.php";
use ChillyLean\EsimAccessCatalogue;
$row = ["packageCode"=>"AA1","slug"=>"AA_1_7","name"=>"A 1GB","locationCode"=>"AA","locationName"=>"Aland","volume"=>1073741824,"duration"=>7,"durationUnit"=>"DAY","retailPrice"=>35000,"currencyCode"=>"USD","speed"=>"4G","fupPolicy"=>"","operators"=>["Op"]];
$rows = [$row, $row, array_merge($row,["packageCode"=>"AA2","slug"=>"","retailPrice"=>20000]), array_merge($row,["packageCode"=>"AA3","slug"=>"AA_3","retailPrice"=>10000])];
$r = EsimAccessCatalogue::validate($rows);
assert(count($r["valid"])===2 && $r["rejected"]===2);
$sel = EsimAccessCatalogue::selectPerDestination($r["valid"],1);
assert($sel[0]->packageCode==="AA3");
assert($sel[0]->priceDecimal()==="1.00");
assert($sel[0]->dataLabel()==="1 GB");
$fp = $sel[0]->finePrint();
assert(!isset($fp["_chilly_fup"]));
assert(EsimAccessCatalogue::sign("1","r","a","{}","s")===hash_hmac("sha256","1ra{}","s"));
echo "behaviour OK";
'''
        out = subprocess.run([php,"-d","zend.assertions=1","-d","assert.exception=1","-r",code],cwd=ROOT,capture_output=True,text=True)
        self.assertEqual(out.returncode,0,out.stderr)
        self.assertIn("behaviour OK",out.stdout)
