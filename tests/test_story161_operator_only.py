"""Story 161: operator-only gateway, no cloud-direct path."""
import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = R / "wp-content/plugins/chilly-sweeproute"
def read(p): return p.read_text() if p.exists() else ""
CORE=read(P/"src/SweepRouteCore.php"); GW=read(P/"src/Gateway.php")
WH=read(P/"src/Webhook.php"); MAIN=read(P/"chilly-sweeproute.php")
ALL=CORE+GW+WH+MAIN
class TestOperatorOnly(unittest.TestCase):
    def test_no_cloud_direct(self):
        for bad in ["sweeproute-cloud-worker","payment.confirmed",
                    "webhookSecret","minGrossAmount","feeTerms","custody",
                    "'Bearer '","'/v1/invoices'"]:
            self.assertNotIn(bad, ALL, bad)
    def test_operator_contract(self):
        for tok in ["operator-testnet.blackbyte.net","/api/v1/invoices",
                    "X-API-Key","baseAmount","payment.complete","paymentId",
                    "expectedAmount","platformFee","operatorFee","netAmount"]:
            self.assertIn(tok, ALL, tok)
    def test_cloud_hosts_refused_in_code(self):
        self.assertIn("is_cloud_host", CORE)
if __name__=="__main__": unittest.main()
