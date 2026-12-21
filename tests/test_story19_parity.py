import json, pathlib, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
def read(p): return (ROOT/p).read_text()
class Story19(unittest.TestCase):
    def test_contract(self):
        s=read("stories/STORY-19-parity-defect-footer-support.md").lower()
        for k in ["coming-soon","policy-as-code","footer","chatbot","noindex","forbidden","phone check"]:
            self.assertIn(k,s)
    def test_coming_soon_fix_and_policy(self):
        php=read("wp-content/plugins/example-hello-v2/example-hello-v2.php")
        for k in ["woocommerce_coming_soon","woocommerce_store_pages_only","chilly_catalogue_host_ok","data-parity"]:
            self.assertIn(k,php)
        reg=json.loads(read("policy/defects.json"))
        self.assertTrue(reg["defects"])
        for d in reg["defects"]:
            for k in ["id","clause","test","marker"]: self.assertTrue(d.get(k),d)
        gate=read("scripts/factory/policy_gate.py")
        self.assertIn("defects.json",gate)
    def test_footer_support_chatbot_seo(self):
        footer=read("wp-content/themes/chilly-lean/parts/footer.html")
        for k in ["/support/","/privacy-policy/","/terms/","/refund-policy/","/my-account/","Help centre","Partner"]:
            self.assertIn(k,footer)
        php=read("wp-content/plugins/example-hello-v2/example-hello-v2.php")
        for k in ["chilly_support","chilly_chatbot","chilly_seo_meta","wp_insert_post","check_admin_referer","honeypot","noindex"]:
            self.assertIn(k,php)
        js=read("wp-content/themes/chilly-lean/assets/chatbot.js")
        for k in ["chilly-chat","Escape","support"]: self.assertIn(k,js)
        css=read("wp-content/themes/chilly-lean/style.css")
        for k in [".chilly-footer-grid",".chilly-chat-panel",".chilly-login-card"]: self.assertIn(k,css)
    def test_no_contaminated_require(self):
        php=read("wp-content/plugins/example-hello-v2/example-hello-v2.php")
        if "FactoryDashboard.php" in php:
            self.assertTrue((ROOT/"wp-content/plugins/example-hello-v2/src/FactoryDashboard.php").exists())
    def test_smoke_qa_markers(self):
        smoke=read("scripts/staging_smoke.mjs")
        for k in ["coming-soon","Great things are on the horizon","data-parity"]: self.assertIn(k,smoke)
        qa=read("qa-uiux/run.mjs")
        for k in ["footer-links","support-page","chatbot","seo-meta"]: self.assertIn(k,qa)
if __name__=="__main__": unittest.main()
