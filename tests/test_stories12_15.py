import pathlib, sys, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT/"wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
SMOKE = (ROOT/"scripts/staging_smoke.mjs").read_text()
class T(unittest.TestCase):
    def test_supplier_import_dry_run(self):
        src = ROOT/"wp-content/plugins/example-hello-v2/src/SupplierCatalogue.php"
        self.assertTrue(src.exists(), "SupplierCatalogue.php missing")
        t = src.read_text()
        for s in ["declare(strict_types=1)", "SupplierRow", "duplicate"]:
            self.assertIn(s, t)
        for s in ["chilly_supplier_import", "'draft'", "_chilly_supplier_sku", "data-supplier-import"]:
            self.assertIn(s, PLUGIN)
        self.assertIn("data-supplier-import", SMOKE)
    def test_verdict_gate(self):
        sys.path.insert(0, str(ROOT/"scripts/factory"))
        import verdict_gate as vg
        ok = [{"lane":"rev-1","role":"reviewer","verdict":"PASS","head":"abc"},
              {"lane":"sec-1","role":"security","verdict":"PASS","head":"abc"}]
        self.assertTrue(vg.check(ok, head="abc", builder_lane="build-1", high=True)[0])
        self.assertFalse(vg.check(ok, head="xyz", builder_lane="build-1", high=True)[0])
        same = [dict(ok[0], lane="build-1"), ok[1]]
        self.assertFalse(vg.check(same, head="abc", builder_lane="build-1", high=True)[0])
        fail = [dict(ok[0], verdict="FAIL"), ok[1]]
        self.assertFalse(vg.check(fail, head="abc", builder_lane="build-1", high=True)[0])
        self.assertFalse(vg.check(ok[:1], head="abc", builder_lane="build-1", high=True)[0])
        self.assertFalse(vg.check(ok, head="abc", builder_lane="", high=True)[0])
        self.assertFalse(vg.check(ok, head="abc", builder_lane=None, high=True)[0])
    def test_meter(self):
        sys.path.insert(0, str(ROOT/"scripts/factory"))
        import meter
        self.assertEqual(meter.lead_min(1000, 1000+3600), 60.0)
        row = meter.row("story-x", start=1000, end=4600)
        self.assertIn("60", row); self.assertIn("unknown", row)
        with self.assertRaises(ValueError): meter.row("s", 0, 60, tokens=-1)
        import tempfile, os
        with tempfile.TemporaryDirectory() as d:
            f = os.path.join(d, "meter.json")
            meter.record(f, "story-x", "start", ts=1000)
            meter.record(f, "story-x", "end", ts=4600)
            import json as _j; data = _j.load(open(f))
            self.assertEqual(meter.lead_min(data["story-x"]["start"], data["story-x"]["end"]), 60.0)
    def test_checkout_dry_run(self):
        src = ROOT/"wp-content/plugins/example-hello-v2/src/CheckoutDryRun.php"
        self.assertTrue(src.exists(), "CheckoutDryRun.php missing")
        t = src.read_text()
        for s in ["declare(strict_types=1)", "enum CheckoutState", "dry_run_complete"]:
            self.assertIn(s, t)
        for s in ["chilly_checkout_dry_run", "data-checkout-dry-run", "INSERT IGNORE"]:
            self.assertIn(s, PLUGIN)
        self.assertIn("data-checkout-dry-run", SMOKE)
        self.assertNotIn("provision", t.lower().replace("no provisioning",""))
if __name__ == "__main__": unittest.main()
