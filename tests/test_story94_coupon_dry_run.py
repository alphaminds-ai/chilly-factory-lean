"""Story 94: coupon dry-run check, Saily 32/55 (DEF-055)."""
import json, pathlib, re, unittest
R = pathlib.Path(__file__).resolve().parents[1]
THEME = (R / "wp-content/themes/chilly-lean/functions.php").read_text()
CSS = (R / "wp-content/themes/chilly-lean/style.css").read_text()
JS = (R / "wp-content/themes/chilly-lean/assets/destination.js").read_text()
PLUGIN = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-94-coupon-dry-run.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())

class Story94(unittest.TestCase):
    def test_field_in_cart_and_checkout(self):
        # One shared panel builder serves cart and checkout, so the
        # field markup appears once and renders in both panels.
        self.assertIn('data-coupon-dry-run="1"', THEME)
        self.assertIn('name="chilly_coupon_code"', THEME)
        self.assertIn("chilly-coupon-code-' . $kind", THEME)
        self.assertIn("Check code (dry-run)", THEME)
        self.assertIn('aria-live="polite"', THEME)
        self.assertIn(".chilly-coupon-code{min-height:44px", CSS)
        self.assertIn(".chilly-coupon-check{min-height:44px", CSS)
        panel = THEME.index("function chilly_lean_cart_checkout_panel")
        field = THEME.index('data-coupon-dry-run="1"', panel)
        total = THEME.index("chilly-cart-total-row", panel)
        self.assertGreater(field, total)
    def test_format_validation(self):
        self.assertIn("function chilly_coupon_dry_run_decision", PLUGIN)
        self.assertIn(r"'/^[A-Z0-9][A-Z0-9_-]{2,31}$/'", PLUGIN)
        self.assertIn("'invalid-format'", PLUGIN)
        self.assertIn("strtoupper( trim(", PLUGIN)
        self.assertIn("That code format is not valid", PLUGIN)
    def test_codes_only_from_admin_option_or_filter(self):
        self.assertIn("get_option( 'chilly_coupon_dry_run_codes'", PLUGIN)
        self.assertIn("apply_filters( 'chilly_coupon_dry_run_codes'", PLUGIN)
        self.assertIn("update_option( 'chilly_coupon_dry_run_codes'", PLUGIN)
        # No hardcoded discount claim in the coupon code path.
        start = PLUGIN.index("Story 94 (DEF-055)")
        block = PLUGIN[start:start + 9000]
        self.assertNotRegex(block, r"\d+\s*(%|percent|off\b)")
        self.assertNotIn("WC_Coupon", block)
        self.assertNotIn("wp_insert_post", block)
        self.assertNotIn("update_option( 'chilly_coupon_dry_run_codes', array( '", PLUGIN)
    def test_honest_unknown_and_recognised(self):
        self.assertIn("That code is not recognised", PLUGIN)
        self.assertIn("recognised for dry-run checking only", PLUGIN)
        self.assertIn("No discount has been applied", PLUGIN)
        self.assertIn("your total is unchanged", PLUGIN)
        self.assertIn("'unknown'", PLUGIN)
        self.assertIn("'recognised-dry-run'", PLUGIN)
        self.assertIn("DEF-055", STORY)
        self.assertIn("Saily items 32 and 55", STORY)
    def test_totals_and_payment_unchanged(self):
        self.assertIn("coupon_state=", PLUGIN)
        self.assertNotIn("wp_ajax", PLUGIN.split("Story 94 (DEF-055)")[1].split("Story 65")[0])
        self.assertIn('class="chilly-pay-btn" disabled', THEME)
        self.assertNotIn("pay.disabled = false", JS)
        # No script call at all: plain form post and redirect,
        # so nothing in the browser can rewrite the total.
        self.assertNotIn("fetch(", JS)
        self.assertIn("admin-post.php", THEME)
        self.assertIn("chilly_coupon_return", THEME)
    def test_nonce_rate_limit_host_gate(self):
        self.assertIn("wp_nonce_field( 'chilly_coupon_dry_run'", THEME)
        self.assertIn("check_admin_referer( 'chilly_coupon_dry_run' )", PLUGIN)
        self.assertIn("admin_post_nopriv_chilly_coupon_dry_run_check", PLUGIN)
        self.assertIn("admin_post_chilly_coupon_dry_run_check", PLUGIN)
        self.assertIn("chilly_coupon_rate_count( $ip ) > 20", PLUGIN)
        self.assertIn("chilly_coupon_rate_cleanup_cron", PLUGIN)
        # Login and support counters keep their exact buckets.
        self.assertIn("array( 'login', 'loginmail', 'verify', 'verifymail', 'codeattempt' )", PLUGIN)
        self.assertIn("Too many coupon checks", PLUGIN)
        handler = PLUGIN.index("function chilly_coupon_dry_run_check")
        self.assertIn("chilly_catalogue_host_ok()", PLUGIN[handler:handler + 900])
    def test_admin_page_locked(self):
        self.assertIn("chilly_coupon_dry_run_admin", PLUGIN)
        self.assertIn("current_user_can( 'manage_options' )", PLUGIN)
        self.assertIn("check_admin_referer( 'chilly_coupon_dry_run_save' )", PLUGIN)
        self.assertIn("array_slice( $codes, 0, 50 )", PLUGIN)
        self.assertIn("gives no discount in dry-run", PLUGIN)
    def test_qa_coupon_94_all_views(self):
        self.assertIn('rec("coupon-94"', QA)
        start = QA.index("STORY 94")
        block = QA[start:start + 4200]
        self.assertIn("invalid-format", block)
        self.assertIn("not recognised", block)
        self.assertIn("totalBefore", block)
        self.assertIn("payDisabled", block)
        self.assertIn("overflow", block)
        self.assertIn("view.scheme", block)
        self.assertIn(".slice(0, 1000)", block)
    def test_first_pass_checklist_applied(self):
        self.assertIn("Story ask: does Story 94", STORY)
        acdsp = STORY[STORY.index("## Ask Check Decide Save Pick"):]
        self.assertNotRegex(acdsp, r"<[a-z/][^>]*>")
        self.assertIn("first-pass checklist from Story 93", STORY)
        self.assertIn("Version: 1.4.0", PLUGIN)
        self.assertIn("Version: 2.4.0", CSS)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-055")
        self.assertEqual(ids[i - 1], "DEF-054")
        self.assertIn("coupon-94", DEFECTS["defects"][i]["marker"])
        self.assertEqual(DEFECTS["defects"][i]["test"],
                         "tests/test_story94_coupon_dry_run.py")
if __name__ == "__main__":
    unittest.main()
