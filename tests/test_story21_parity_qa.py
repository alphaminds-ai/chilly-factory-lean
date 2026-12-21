import json, pathlib, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
def read(p): return (ROOT/p).read_text()
class Story21(unittest.TestCase):
    def test_privacy_repair_and_cache(self):
        php=read("wp-content/plugins/example-hello-v2/example-hello-v2.php")
        for k in ["chilly_parity_pages_v2","DEF-008","data-privacy","chilly_staging_no_cache","X-LiteSpeed-Purge","nocache_headers"]:
            self.assertIn(k,php)
    def test_policy_register_complete(self):
        reg=json.loads(read("policy/defects.json"))
        ids=[d["id"] for d in reg["defects"]]
        for i in ["DEF-008","DEF-009","DEF-010"]: self.assertIn(i,ids)
        for d in reg["defects"]:
            for k in ["id","name","clause","test","marker"]: self.assertTrue(d.get(k),d)
            self.assertTrue((ROOT/d["test"]).exists(),d)
    def test_qa_smoke_markers(self):
        qa=read("qa-uiux/run.mjs")
        for k in ["privacy-page","shop-catalogue","footer-links","chatbot","login-card","social-disabled","dashboard-wallet","chatbot-close","affiliate-surface","reseller-surface","seo-meta","coming-soon-absent","destination-page","destination-plan-rows"]:
            self.assertIn(k,qa)
        smoke=read("scripts/staging_smoke.mjs")
        self.assertIn('parity.privacy !== "publish"',smoke)
    def test_evidence_gaps_named(self):
        ev=read("EVIDENCE.md").lower()
        for k in ["social provider","ai chatbot","multisite","daily catalogue","tokens/human"]:
            self.assertIn(k,ev)
if __name__=="__main__": unittest.main()
