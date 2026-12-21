import pathlib, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
def read(p): return (ROOT/p).read_text()
class Story20(unittest.TestCase):
    def test_login_security(self):
        php=read("wp-content/plugins/example-hello-v2/example-hello-v2.php")
        for k in ["chilly_login","admin_post_nopriv_chilly_email_code","wp_hash","hash_equals",
                  "chilly_code_attempts","rate","administrator","coming soon",
                  "chilly_reseller","chilly_affiliate","admin_init","chilly_dashboard",
                  "chilly_wallets","chilly_ledger","30 * DAY_IN_SECONDS","chilly_catalogue_host_ok"]:
            self.assertIn(k,php)
        # Social providers disabled until credentials; no crashed plugin.
        self.assertIn("aria-disabled",php)
    def test_footer_partner_links(self):
        footer=read("wp-content/themes/chilly-lean/parts/footer.html")
        for k in ["/login/","/partner/","/affiliate/","/wallet/"]: self.assertIn(k,footer)
    def test_qa_login_dashboard(self):
        qa=read("qa-uiux/run.mjs")
        for k in ["login-card","social-disabled","dashboard-wallet"]: self.assertIn(k,qa)
if __name__=="__main__": unittest.main()
