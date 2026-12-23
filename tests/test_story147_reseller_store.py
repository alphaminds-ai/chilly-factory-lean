"""Story 147: reseller store provisioning, dry-run only."""
import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
PURE = (R / "wp-content/plugins/example-hello-v2/src/ResellerStore.php").read_text()
STORY = (R / "stories/STORY-147-reseller-store.md").read_text()

class Story147(unittest.TestCase):
    def test_pure_rules(self):
        for needle in ("slugOk", "slugReserved", "colorOk", "logoOk", "priceCents",
                       ".png", ".webp", "intdiv"):
            self.assertIn(needle, PURE)
        self.assertNotIn(".svg", PURE.replace("SVG", ""))
        self.assertNotIn("get_user_meta", PURE)

    def test_provisioning_guards(self):
        for needle in ("chilly_store_save", "check_admin_referer( 'chilly_store_save' )",
                       "chilly_reseller", "INSERT IGNORE INTO {$wpdb->options}",
                       "chilly_store_slug_", "chilly_catalogue_host_ok"):
            self.assertIn(needle, PHP)

    def test_storefront_catalogue_no_supplier(self):
        start = PHP.index("function chilly_store_shortcode")
        end = PHP.index("add_shortcode( 'chilly_store'")
        body = PHP[start:end]
        self.assertIn("chilly_store_catalogue", body)
        self.assertIn("dry-run disabled", body)
        for forbidden in ("_chilly_supplier", "ESIMACCESS", "supplier_cost", "wholesale"):
            self.assertNotIn(forbidden, body)
        cat = PHP[PHP.index("function chilly_store_catalogue"):start]
        self.assertIn("post_status = 'publish'", cat)
        self.assertNotIn("_chilly_supplier", cat)

    def test_simulation_idempotent_conditional_debit(self):
        start = PHP.index("function chilly_store_simulate")
        body = PHP[start:PHP.index("add_action( 'admin_post_chilly_store_simulate'")]
        for needle in ("check_admin_referer", "balance_cents >= %d",
                       "INSERT IGNORE INTO $o", "store_simulation",
                       "START TRANSACTION", "ROLLBACK"):
            self.assertIn(needle, body)

    def test_story_contract(self):
        self.assertIn("Ask Check Decide Save Pick", STORY)
        self.assertIn("dry-run", STORY.lower())

if __name__ == "__main__":
    unittest.main()
