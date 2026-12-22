"""Story 75: support operations admin view (DEF-036).

Shape assertions tie code to contract (repo pattern; PHP not executed).
Audit basis main 3237647: private ticket posts, delete-account meta
only, claim row never cleared, no admin inbox.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-75-support-ops.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
BLOCK = P.split("Story 75 (DEF-036): support operations")[1]
RENDER = BLOCK.split("function chilly_support_ops_render")[1].split("function chilly_support_ops_resolve")[0]
RESOLVE = BLOCK.split("function chilly_support_ops_resolve(): void")[1]

class Story75(unittest.TestCase):
    def test_admin_only_inbox_and_filter(self):
        self.assertIn("add_menu_page( 'Support inbox', 'Support inbox', 'manage_options', 'chilly-support-inbox'", BLOCK)
        self.assertIn("add_action( 'admin_menu', 'chilly_support_ops_menu' )", BLOCK)
        # Render re-checks capability and host; menu alone is not the gate.
        self.assertIn("! chilly_catalogue_host_ok() || ! current_user_can( 'manage_options' )", RENDER)
        self.assertIn("array( 'response' => 403 )", RENDER)
        # Status filter allowlist, unknown narrows to pending.
        self.assertIn("in_array( $raw, array( 'pending', 'resolved', 'all' ), true ) ? $raw : 'pending'", BLOCK)
        self.assertIn("chilly_support_ops_status_filter(", RENDER)
        # Private tickets only, bounded list, legacy no-meta = pending.
        self.assertIn("'post_status' => 'private'", RENDER)
        self.assertIn("'posts_per_page' => 50", RENDER)
        self.assertIn("'compare' => 'NOT EXISTS'", RENDER)
        self.assertIn("return 'resolved' === $meta ? 'resolved' : 'pending';", BLOCK)
        self.assertIn("str_starts_with( $title, 'Support ticket:' )", BLOCK)
        self.assertIn('data-support-ops="inbox"', RENDER)
        # No public surface: no shortcode, no nopriv handler.
        self.assertNotIn("add_shortcode", BLOCK)
        self.assertNotIn("admin_post_nopriv_chilly_support_ops", BLOCK)
        self.assertNotIn("wp_ajax", BLOCK)
    def test_new_tickets_carry_status(self):
        handler = P.split("function chilly_support_ticket")[1].split("function chilly_chatbot")[0]
        self.assertIn("add_post_meta( $ticket_id, '_chilly_ticket_status', 'pending', true )", handler)
        self.assertIn("'refund' === $source ? 'refund' : 'general'", handler)  # Story 86 refund category, else general
    def test_resolve_decision_and_nonce(self):
        self.assertIn("if ( ! $can_manage || ! $host_ok ) { return 'forbidden'; }", BLOCK)
        self.assertIn("if ( ! $is_ticket ) { return 'not-ticket'; }", BLOCK)
        self.assertIn("'resolved' === $status ? 'already-resolved' : 'resolve'", BLOCK)
        self.assertLess(RESOLVE.index("'POST' !== $method"),
                        RESOLVE.index("check_admin_referer( 'chilly_support_ops_resolve_' . $ticket_id )"))
        self.assertIn("wp_nonce_field( 'chilly_support_ops_resolve_' . $ticket->ID", RENDER)
        self.assertIn("add_action( 'admin_post_chilly_support_ops_resolve', 'chilly_support_ops_resolve' )", BLOCK)
        # Resolved meta is written before the claim is touched.
        self.assertLess(RESOLVE.index("update_post_meta( $ticket_id, '_chilly_ticket_status', 'resolved' )"),
                        RESOLVE.index("DELETE FROM {$wpdb->options}"))
    def test_claim_cleared_safely(self):
        # Clearable only when claim value is exactly this ticket id.
        self.assertIn("(string) $ticket_id === $claim_value", BLOCK)
        self.assertIn("chilly_support_ops_claim_clearable( $claim_value, $ticket_id )", RESOLVE)
        # Compare-and-delete on name AND value, never unconditional.
        self.assertIn("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s\", $claim_name, (string) $ticket_id", RESOLVE)
        self.assertNotIn("delete_option( $claim_name", BLOCK)
        self.assertIn("chilly_delete_request_claim_name( $user_id )", RESOLVE)
        self.assertIn("'delete-account' === $category && $user_id > 0", RESOLVE)
        # Mismatch / unknown storage keeps the claim and says so in state.
        for outcome in ("mismatch-kept", "unknown-kept", "already-clear", "cleared"):
            self.assertIn(outcome, RESOLVE)
        self.assertIn("resolved-claim-kept", RESOLVE)
        self.assertIn("chilly_db_last_error()", RESOLVE)
    def test_audit_note_no_email_no_personal_public(self):
        self.assertIn("add_post_meta( $ticket_id, '_chilly_ticket_audit', chilly_support_ops_audit_note( get_current_user_id(), gmdate( 'Y-m-d H:i:s' ), $claim_outcome ) )", RESOLVE)
        self.assertIn("no email sent by this action", BLOCK)
        for banned in ("wp_mail", "wp_delete_user", "delete_user", "error_log",
                       "post_content", "user_email", "Contact:"):
            self.assertNotIn(banned, BLOCK, banned)
        # Redirect carries only a fixed state word.
        self.assertIn("admin.php?page=chilly-support-inbox&support_ops=' . $state", RESOLVE)
    def test_qa_locked_clause_and_defect(self):
        self.assertIn('rec("support-ops-locked"', QA)
        clause = QA.split("STORY 75")[1].split("STORY 80")[0]
        # Story 77 (DEF-038): fetch with redirects off, never navigate
        # to wp-admin/wp-login where the host challenge intercepts.
        self.assertIn('adminLockedFetch("/wp-admin/admin.php?page=chilly-support-inbox")', clause)
        self.assertNotIn('go("/wp-admin', clause)
        self.assertIn("data-support-ops", clause)
        for banned in ("page.click", "page.fill", "request.post"):
            self.assertNotIn(banned, clause, banned)
        self.assertIn("DEF-036", STORY)
        self.assertIn("issue #113", STORY)
        self.assertIn("support-ops-locked", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(len(ids), len(set(ids)))
        self.assertEqual(ids, sorted(ids))  # append order, never exact tail
        i = ids.index("DEF-036")
        self.assertEqual(ids[i - 1], "DEF-035")  # anchored neighbour only
        entry = DEFECTS["defects"][i]
        self.assertEqual(entry["test"], "tests/test_story75_support_ops.py")
        self.assertIn("support-ops-locked", entry["marker"])
if __name__ == "__main__":
    unittest.main()
