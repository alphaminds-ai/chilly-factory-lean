import pathlib, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
PHP = (ROOT/"wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
class T(unittest.TestCase):
    def test_schema3_tables(self):
        for s in ["EXAMPLE_HELLO_V2_SCHEMA_VERSION', 3", "chilly_wallets", "chilly_orders", "chilly_ledger",
                  "UNIQUE KEY idempotency_key", "dbDelta", "balance_cents >= 1000", "999001", "data-db-proof"]:
            self.assertIn(s, PHP)
    def test_no_public_trigger(self):
        self.assertNotIn("register_rest_route", PHP)
        self.assertNotIn("wp_ajax_nopriv", PHP)
    def test_smoke_asserts_proof(self):
        smoke = (ROOT/"scripts/staging_smoke.mjs").read_text()
        self.assertIn("dbProof", smoke); self.assertIn("debitsOk", smoke)
if __name__ == "__main__": unittest.main()
