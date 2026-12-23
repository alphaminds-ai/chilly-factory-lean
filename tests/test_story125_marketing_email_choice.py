"""Story 125 (DEF-096): marketing email choice, default No, no send."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-125-marketing-email-choice.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
BLOCK = PHP.split("Story 125: marketing email choice", 1)[1].split("Story 116:", 1)[0]
SECTION = BLOCK.split("function chilly_marketing_email_section", 1)[1].split(
    "function chilly_marketing_email_save", 1)[0]
SAVE = BLOCK.split("function chilly_marketing_email_save", 1)[1]

def choice(saved):
    """Mirror of the PHP rule, exercised with bad fixtures below."""
    return "yes" if saved == "yes" else "no"

class Story125(unittest.TestCase):
    def test_contract_and_defect_unique(self):
        self.assertIn("DEF-096", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids.count("DEF-096"), 1)
        self.assertEqual(len(ids), len(set(ids)), "duplicate defect ids")

    def test_default_no_bad_fixtures(self):
        for saved in ("", None, "no", "YES", "Yes", "1", "true", " yes",
                      "yes ", [], {}, 1, True):
            self.assertEqual(choice(saved), "no", repr(saved))
        self.assertEqual(choice("yes"), "yes")
        self.assertIn("'yes' === $saved ? 'yes' : 'no'", BLOCK)
        self.assertIn("get_user_meta( $user_id, 'chilly_marketing_email_opt_in', true )", BLOCK)

    def test_opt_in_and_opt_out_save_own_account_only(self):
        self.assertIn("'yes' !== $raw && 'no' !== $raw", SAVE)
        self.assertLess(SAVE.index("'yes' !== $raw"),
                        SAVE.index("update_user_meta"))
        self.assertIn("update_user_meta( $user->ID, 'chilly_marketing_email_opt_in', $raw )", SAVE)
        for banned in ("$_POST['user", "$_GET['user", "$_REQUEST"):
            self.assertNotIn(banned, BLOCK)
        self.assertIn("is_string( $_POST['marketing_email'] )", SAVE)
        self.assertIn("sanitize_text_field( wp_unslash( $_POST['marketing_email'] ) )", SAVE)

    def test_capability_nonce_method_host_gates(self):
        self.assertIn("current_user_can( 'read' )", SECTION)
        self.assertIn("current_user_can( 'read' )", SAVE)
        self.assertIn("is_user_logged_in()", SECTION)
        self.assertIn("chilly_catalogue_host_ok()", SECTION)
        self.assertIn("chilly_catalogue_host_ok()", SAVE)
        self.assertIn("wp_nonce_field( 'chilly_marketing_email'", SECTION)
        self.assertIn("check_admin_referer( 'chilly_marketing_email' )", SAVE)
        order = ["'POST' !== $method", "check_admin_referer",
                 "current_user_can( 'read' )", "update_user_meta"]
        pos = [SAVE.index(x) for x in order]
        self.assertEqual(pos, sorted(pos))
        self.assertIn("add_action( 'admin_post_chilly_marketing_email'", BLOCK)
        self.assertNotIn("admin_post_nopriv_chilly_marketing_email", BLOCK)
        self.assertIn("woocommerce_account_dashboard', 'chilly_marketing_email_section', 15", BLOCK)

    def test_escaping_and_radios(self):
        for needle in ("esc_attr( $choice )", "esc_html__(", "esc_url( admin_url(",
                       'type="radio"', 'name="marketing_email"',
                       'value="yes"', 'value="no"',
                       "checked( $choice, 'yes', false )",
                       "checked( $choice, 'no', false )",
                       "is_string( $_GET['marketing_email'] )"):
            self.assertIn(needle, SECTION)

    def test_no_email_sent_transactional_unchanged(self):
        for banned in ("wp_mail", "wp_new_user_notification",
                       "woocommerce_email", "add_filter( 'wp_mail",
                       "pre_wp_mail", "phpmailer"):
            self.assertNotIn(banned, BLOCK)
        self.assertIn("Saving this choice does not send you an email", SECTION)
        self.assertIn("Order, login and other needed email will still be sent", SECTION)

    def test_qa_logged_out_absent(self):
        self.assertIn('"marketing-email-125"', QA)
        self.assertIn("data-marketing-email", QA)

if __name__ == "__main__":
    unittest.main()
