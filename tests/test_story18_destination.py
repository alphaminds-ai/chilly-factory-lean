import pathlib, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
class Story18(unittest.TestCase):
    def test_contract(self):
        s=(ROOT/"stories/STORY-18-destination-page.md").read_text().lower()
        for k in ["approved by sohail","rules unchanged","never pass","dry-run","phone check","forbidden"]:
            self.assertIn(k,s)
    def test_destination_template_and_renderer(self):
        tpl=(ROOT/"wp-content/themes/chilly-lean/templates/taxonomy-product_cat.html").read_text()
        self.assertIn("chilly_destination",tpl)
        self.assertIn("template-part",tpl)
        fn=(ROOT/"wp-content/themes/chilly-lean/functions.php").read_text()
        for k in ["function chilly_lean_destination","get_queried_object","product_cat",
                  "chilly-breadcrumb","chilly-plan-row","type=\"radio\"","checked",
                  "chilly-selected-price","data-destination-page","Plans updating",
                  "not provided by supplier","disabled","dry-run","esc_html","esc_attr","esc_url"]:
            self.assertIn(k,fn)
        for bad in ["190+","SoftBank","KDDI","5G Ready"]:
            self.assertNotIn(bad,fn)
    def test_selection_script_and_styles(self):
        js=(ROOT/"wp-content/themes/chilly-lean/assets/destination.js").read_text()
        for k in ["chilly-plan-row","chilly-selected-price","change","data-price-label"]:
            self.assertIn(k,js)
        css=(ROOT/"wp-content/themes/chilly-lean/style.css").read_text()
        for k in [".chilly-plan-row","min-height:48px",".chilly-breadcrumb",".chilly-checkout-btn"]:
            self.assertIn(k,css)
    def test_qa_clauses(self):
        run=(ROOT/"qa-uiux/run.mjs").read_text()
        for k in ["destination-breadcrumb-heading","destination-plan-rows",
                  "destination-fineprint","destination-selection-price",
                  "destination-checkout-dryrun","destination-tap-targets"]:
            self.assertIn(k,run)
    def test_coming_soon_disabled_test2_only(self):
        php=(ROOT/"wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
        self.assertIn("woocommerce_coming_soon",php)
        self.assertIn("chilly_catalogue_host_ok",php)
if __name__=="__main__": unittest.main()
