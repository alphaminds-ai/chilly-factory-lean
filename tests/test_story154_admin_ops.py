"""Story 154: admin operations dashboard first slice."""
import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-154-admin-ops.md").read_text()
BLOCK = P.split("Story 154: admin operations")[1]

class Story154(unittest.TestCase):
    def test_admin_only_menu_and_render(self):
        self.assertIn("add_menu_page( 'Chilly Ops', 'Chilly Ops', 'manage_options', 'chilly-ops'", BLOCK)
        self.assertIn("add_action( 'admin_menu', 'chilly_ops_menu' )", BLOCK)
        self.assertIn("! chilly_catalogue_host_ok() || ! current_user_can( 'manage_options' )", BLOCK)
        self.assertIn("array( 'response' => 403 )", BLOCK)
        self.assertIn("check_admin_referer( 'chilly_ops_refresh' )", BLOCK)
        self.assertIn("wp_nonce_field( 'chilly_ops_refresh'", BLOCK)
        for banned in ("add_shortcode", "admin_post_nopriv", "wp_ajax", "user_email"):
            self.assertNotIn(banned, BLOCK, banned)
    def test_sections_and_unknown_states(self):
        for section in ("dry-run","provisioning","ledger","audit","supplier","catalogue","zero-total"):
            self.assertIn(f'data-ops-section="{section}"', BLOCK)
        self.assertIn("Dry-run ON. Payment, provisioning, payout and refund are disabled", BLOCK)
        self.assertIn("No provisioning queue is connected yet", BLOCK)
        self.assertIn("unknown, not connected. No supplier key or cost is shown", BLOCK)
        self.assertIn("No zero-total approval queue is connected yet", BLOCK)
        self.assertIn("chilly_catalogue_derived()", BLOCK)
    def test_integer_cents_and_reconcile(self):
        self.assertIn("intdiv( $abs, 100 )", BLOCK)
        self.assertNotIn("/ 100", BLOCK)
        self.assertIn("function chilly_ops_reconcile_state", BLOCK)
        self.assertIn("LIMIT 10", BLOCK)
        self.assertIn("UNION SELECT user_id", BLOCK)
        self.assertIn("return 'unknown';", BLOCK)
        self.assertIn("$wpdb->last_error", BLOCK)
        self.assertIn("esc_html( sanitize_key(", BLOCK)
    def test_qa_locked_and_contract(self):
        self.assertIn('rec("chilly-ops-locked"', QA)
        self.assertIn('adminLockedFetch("/wp-admin/admin.php?page=chilly-ops")', QA)
        self.assertIn("## Ask Check Decide Save Pick", STORY)
        self.assertIn("Story ask:", STORY)
