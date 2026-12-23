"""Story 65: delete-account request flow, never instant deletion."""
import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
CSS = (R / "wp-content/themes/chilly-lean/style.css").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-65-delete-account-request.md").read_text()
BLOCK = P.split("Story 65: delete-account request")[1].split("add_action( 'admin_post_chilly_delete_request', 'chilly_delete_request_submit' );")[0] + "add_action( 'admin_post_chilly_delete_request', 'chilly_delete_request_submit' );"
DECISION = BLOCK.split("function chilly_delete_request_decision")[1].split("function chilly_delete_request_claim_name")[0]
RENDER = BLOCK.split("function chilly_delete_request_section")[1].split("function chilly_delete_request_submit")[0]
HANDLER = BLOCK.split("function chilly_delete_request_submit")[1]
class Story65(unittest.TestCase):
    def test_decision_exact_confirm(self):
        self.assertIn("'DELETE REQUEST' !== $confirm || '1' !== $understand", DECISION)
        self.assertIn("return 'bad-confirm'", DECISION)
        # Raw strict: no trimming/folding/sanitising of the confirmation.
        for banned in ["trim(", "strtolower", "strtoupper", "sanitize_text_field( $confirm"]:
            self.assertNotIn(banned, DECISION)
        self.assertIn("is_string( $_POST['delete_confirm'] ) ? wp_unslash( $_POST['delete_confirm'] ) : null", HANDLER)
        self.assertIn("is_string( $_POST['delete_understand'] ) ? wp_unslash( $_POST['delete_understand'] ) : null", HANDLER)
        self.assertIn("'POST' !== $method", HANDLER)
        self.assertLess(HANDLER.index("'POST' !== $method"), HANDLER.index("check_admin_referer( 'chilly_delete_request' )"))
        self.assertIn("wp_nonce_field( 'chilly_delete_request'", RENDER)
        self.assertIn("add_action( 'admin_post_chilly_delete_request', 'chilly_delete_request_submit' )", BLOCK)
        self.assertNotIn("admin_post_nopriv_chilly_delete_request", BLOCK)
    def test_decision_roles_admin_logged_out(self):
        order = ["return 'logged-out'", "return 'contact-support'", "return 'already-requested'",
                 "return 'bad-confirm'", "return 'rate-limited'", "return 'create'"]
        pos = [DECISION.index(x) for x in order]
        self.assertEqual(pos, sorted(pos))
        self.assertIn("$allowed = array( 'customer', 'chilly_reseller', 'chilly_affiliate' )", DECISION)
        self.assertIn("$can_manage || array() === $roles || array() !== array_diff( $roles, $allowed )", DECISION)
        self.assertIn("current_user_can( 'manage_options' )", RENDER)
        self.assertIn("current_user_can( 'manage_options' )", HANDLER)
        self.assertIn("! is_user_logged_in()", RENDER)  # logged out: no section
        self.assertIn("add_action( 'woocommerce_account_dashboard', 'chilly_delete_request_section', 20 )", BLOCK)
    def test_render_roles_and_wording(self):
        for marker in ["not deleted instantly", "check who you are",
                       "records, wallet and orders", "explain what is stopping it",
                       "Support will reply to you; we do not promise a time here",
                       "Your account is still open", "Nothing was deleted",
                       "already requested account deletion", "no new request was created",
                       "handled by support", "Contact support", "/support/",
                       'data-delete-request="', "name=\"delete_confirm\"",
                       "name=\"delete_understand\" value=\"1\"",
                       "Type DELETE REQUEST to confirm", "Request account deletion"]:
            self.assertIn(marker, BLOCK, marker)
        # Contact-support branch returns before any form is printed.
        self.assertLess(RENDER.index("'contact-support' === $decision"),
                        RENDER.index('<form method="post"'))
        self.assertIn("return;", RENDER.split('<form method="post"')[0])
        for banned in ["deleted immediately", "delete now", "within 24", "within 30 days",
                       "business days", "guaranteed", "permanently deleted"]:
            self.assertNotIn(banned, BLOCK, banned)
        self.assertIn(".chilly-delete-request{", CSS)
        self.assertIn("min-height:48px", CSS.split("Story 65")[1])
        self.assertIn("overflow-wrap:anywhere", CSS.split("Story 65")[1])
    def test_handler_own_account_ticket_storage(self):
        # Own account only: identity from server, never from input.
        self.assertIn("$user = wp_get_current_user()", HANDLER)
        self.assertIn("'post_author' => $user->ID", HANDLER)
        self.assertIn('"\\nContact: " . $user->user_email', HANDLER)
        for banned in ["$_POST['email']", "$_POST['user_id']", "$_POST['support_email']",
                       "$_GET['email']", "$_REQUEST"]:
            self.assertNotIn(banned, BLOCK, banned)
        # Existing ticket storage reused: private post, support title shape.
        self.assertIn("'post_type' => 'post', 'post_status' => 'private'", HANDLER)
        self.assertIn("'post_title' => 'Support ticket: Delete account request'", HANDLER)
        self.assertIn("Category: delete-account", HANDLER)
        self.assertIn("'_chilly_ticket_category', 'delete-account'", HANDLER)
        self.assertIn("'_chilly_ticket_status', 'pending'", HANDLER)
        self.assertIn("'_chilly_ticket_user_id', $user->ID", HANDLER)
        self.assertEqual(BLOCK.count("wp_insert_post"), 1)  # no second system
    def test_duplicate_claim_idempotent(self):
        self.assertIn("'chilly_delete_request_' . $user_id", BLOCK)
        self.assertIn("INSERT IGNORE INTO {$wpdb->options}", HANDLER)
        self.assertLess(HANDLER.index("INSERT IGNORE"), HANDLER.index("wp_insert_post"))
        self.assertIn("1 !== (int) $claimed", HANDLER)
        self.assertIn("delete_request=already", HANDLER)
        # Already-requested short-circuits before confirm/rate in decision.
        self.assertLess(DECISION.index("return 'already-requested'"),
                        DECISION.index("return 'bad-confirm'"))
        # Section shows already message instead of the form on later visits.
        self.assertLess(RENDER.index("already requested account deletion"),
                        RENDER.index('<form method="post"'))
    def test_rate_limit_and_fail_closed(self):
        # Same shared counter as the support handler (Story 66 name format).
        self.assertIn("$count = chilly_support_rate_count( $ip )", P.split("function chilly_support_ticket")[1])
        self.assertIn("return chilly_support_rate_count( $ip )", BLOCK)
        self.assertIn("chilly_delete_request_rate_count( $ip ) <= 5", HANDLER)
        self.assertIn("chilly_catalogue_host_ok()", HANDLER)
        self.assertIn("null === $already", HANDLER)  # unknown storage fails closed
        self.assertIn("'' !== (string) $wpdb->last_error", BLOCK)
        self.assertIn("is_wp_error( $ticket_id )", HANDLER)
        # Failed ticket releases only its own claim value.
        self.assertIn("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s\", $claim_name, $claim_value", HANDLER)
        self.assertLess(HANDLER.index("is_wp_error( $ticket_id )"),
                        HANDLER.index("delete_request=received"))
    def test_no_deletion_or_side_effects(self):
        for banned in ["wp_delete_user", "delete_user", "wp_logout", "wp_destroy",
                       "update_user_meta", "delete_user_meta", "chilly_wallets",
                       "chilly_ledger", "wc_delete", "error_log", "wp_mail"]:
            self.assertNotIn(banned, BLOCK, banned)
        # Redirects carry only a fixed state word, never personal data.
        for state in ["received", "already", "rejected"]:
            self.assertIn(f"/my-account/?delete_request={state}", HANDLER)
        self.assertNotIn("user_email .", HANDLER.split("wp_safe_redirect")[1])
        self.assertNotIn("ticket_id .", HANDLER.split("delete_request=received")[0].split("wp_safe_redirect")[-1])
    def test_qa_and_contract(self):
        self.assertIn('"delete-request-logged-out"', QA)
        self.assertIn('[data-delete-request="form"]', QA)
        self.assertIn('input[name="delete_confirm"]', QA)
        clause = QA.split("STORY 65")[1].split("console-errors")[0]
        self.assertIn('go("/my-account/")', clause)
        self.assertIn("!delReq.section && !delReq.form && delReq.confirm === 0", clause)
        for banned in ["page.click", "page.fill", "request.post"]:
            self.assertNotIn(banned, clause, banned)
        for marker in ["PR #92", "do not promise instant self-service deletion",
                       "DEF-025", "DEF-026", "test_story65_delete_account_request.py"]:
            self.assertIn(marker, STORY, marker)
if __name__ == "__main__":
    unittest.main()
