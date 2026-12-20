import pathlib, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
class Story17(unittest.TestCase):
    def test_contract_and_gate(self):
        story = (ROOT/"stories/STORY-17-uiux-functional-gate.md").read_text()
        for k in ["catalogue state complete","Forbidden","dry-run","never PASS"]:
            self.assertIn(k.lower(), story.lower())
        run = (ROOT/"qa-uiux/run.mjs").read_text()
        for clause in ["catalogue-complete","search-japan","destination-page",
                       "product-page","product-dryrun-not-purchasable",
                       "plan-selection-navigates","${label}-render","/my-account/",
                       "toggle-flip-persist","console-errors","report.md"]:
            self.assertIn(clause, run)
        # test2 only, no live host, no order/payment/provisioning/account actions
        self.assertIn("https://test2.blackbyte.net", run)
        for bad in ["chilly.red", "add-to-cart&", "checkout/order-pay",
                    "wp-login.php?action=register", "fetch("]:
            self.assertNotIn(bad, run)
        # catalogue floors, four views, screenshots, failure exit
        for k in [">= 3000", ">= 200", "desktop-light", "desktop-dark",
                  "mobile-light", "mobile-dark", "screenshot",
                  "process.exit(fails.length ? 1 : 0)"]:
            self.assertIn(k, run)
        # no hardcoded product/category fallback masking missing live links
        self.assertNotIn("/product/ireland", run)
        self.assertNotIn("/product-category/japan", run)
        wf = (ROOT/".github/workflows/qa-uiux.yml").read_text()
        self.assertIn("workflow_dispatch", wf)
        self.assertIn("upload-artifact", wf)
        self.assertIn("persist-credentials: false", wf)
        self.assertNotIn("pull_request_target", wf)
    def test_page_template_renders_content(self):
        # Account/cart/checkout defect: index template never rendered
        # post-content, so My Account login form was missing.
        for name in ["page.html", "single.html"]:
            tpl = (ROOT/f"wp-content/themes/chilly-lean/templates/{name}").read_text()
            self.assertIn("wp:post-content", tpl)
            self.assertIn("wp:post-title", tpl)
if __name__ == "__main__":
    unittest.main()
