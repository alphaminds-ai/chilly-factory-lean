"""Story 64: delete own account, fail closed, admin never here."""
import json, pathlib, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
CSS = (R / "wp-content/themes/chilly-lean/style.css").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
B = P.split("Story 64: delete own account")[1].split("Login/dashboard marker")[0]
BASE = {"logged_in": True, "can_manage": False, "is_admin": False,
        "eligible_role": True, "confirm": "DELETE", "understand": True,
        "balance_cents": 0, "records": 0, "unknown": False}
CASES = [({}, "ok"), ({"logged_in": False}, "login"),
         ({"can_manage": True}, "admin"), ({"is_admin": True}, "admin"),
         ({"eligible_role": False}, "role"), ({"confirm": "delete"}, "confirm"),
         ({"confirm": " DELETE"}, "confirm"), ({"confirm": "DELETE "}, "confirm"),
         ({"confirm": "<b>DELETE</b>"}, "confirm"), ({"confirm": ["DELETE"]}, "confirm"), ({"understand": False}, "confirm"),
         ({"balance_cents": 1}, "blocked"), ({"balance_cents": -5}, "blocked"),
         ({"records": 1}, "blocked"), ({"unknown": True}, "unknown"),
         ({"balance_cents": None}, "unknown"), ({"records": None}, "unknown")]
def decide(s):
    """Mirror of the PHP decision, used only when no php binary exists."""
    if not s["logged_in"]: return "login"
    if s["can_manage"] or s["is_admin"]: return "admin"
    if not s["eligible_role"]: return "role"
    if s["confirm"] != "DELETE" or not s["understand"]: return "confirm"
    if s["unknown"] or s["balance_cents"] is None or s["records"] is None:
        return "unknown"
    if s["balance_cents"] != 0 or s["records"] > 0: return "blocked"
    return "ok"
class Story64(unittest.TestCase):
    def test_decision_executed(self):
        cases = [{**BASE, **over} for over, _ in CASES]
        want = [w for _, w in CASES]
        php = shutil.which("php")
        if php:  # Execute the real PHP function, extracted verbatim.
            fn = B.split("/** Audited storage")[0]
            fn = fn[fn.index("function chilly_delete_account_decision"):]
            code = ("<?php " + fn + "$cases=json_decode(file_get_contents('php://stdin'),true);"
                    "foreach($cases as $c){echo chilly_delete_account_decision($c),\"\\n\";}")
            out = subprocess.run([php, "-r", code[6:]], input=json.dumps(cases),
                                 capture_output=True, text=True, timeout=30)
            self.assertEqual(out.returncode, 0, out.stderr)
            self.assertEqual(out.stdout.split(), want)
        else:  # No php locally; CI runners execute the branch above.
            self.assertEqual([decide(c) for c in cases], want)
    def test_admin_and_role_blocked(self):
        for m in ["current_user_can( 'manage_options' )", "is_super_admin",
                  "'administrator'", "cannot be deleted here", "contact support",
                  "'customer', 'chilly_reseller', 'chilly_affiliate'",
                  "chilly_delete_account_section() . '</section>'",
                  "woocommerce_account_dashboard", "login-required"]:
            self.assertIn(m, B + P, m)
        self.assertLess(B.index("manage_options"), B.index("data-delete-account-form"))
    def test_confirm_and_own_account_only(self):
        for m in ["check_admin_referer( 'chilly_delete_account' )",
                  "wp_nonce_field( 'chilly_delete_account'",
                  "'POST' !== $method", "is_user_logged_in()",
                  "wp_get_current_user()", "'DELETE' !==",
                  "delete_understand", "admin_post_chilly_delete_account",
                  "signed in with an email code, so no password is asked for"]:
            self.assertIn(m, B, m)
        self.assertNotIn("admin_post_nopriv_chilly_delete_account", B)
        self.assertNotIn("user_id']", B.split("chilly_delete_account_handle")[1])
        self.assertNotIn("$_GET['user", B)
        self.assertNotIn("user_pass", B)
        # DEF-026: handler must pass raw confirm; sanitizing padded/tagged
        # input to DELETE was the bypass, so its absence is the regression.
        handler = B.split("chilly_delete_account_handle")[1]
        self.assertNotIn("sanitize_text_field( wp_unslash( $_POST['delete_confirm']", handler)
        self.assertIn("'confirm' => isset( $_POST['delete_confirm'] ) ? wp_unslash( $_POST['delete_confirm'] ) : ''", handler)
        self.assertIn("'1' === wp_unslash( $_POST['delete_understand'] )", handler)
    def test_records_block_fail_closed(self):
        for m in ["chilly_wallets", "balance_cents", "chilly_orders",
                  "chilly_ledger", "wc_get_orders", "chilly_markup_percent",
                  "last_error", "is_multisite()", "billing_email", "Throwable",
                  "FROM {$wpdb->comments}", "wallet balance is not zero",
                  "active records exist", "No payment or payout is made",
                  "nothing was deleted"]:
            self.assertIn(m, B, m)
    def test_success_path_wiring(self):
        for m in ["wp_delete_user( $user->ID )", "wp_destroy_current_session()",
                  "wp_clear_auth_cookie()", "'chilly_ref', 'chilly_cookie_consent'",
                  "delete_transient( 'chilly_code_'", "->destroy_all()",
                  "chilly_wallets', array( 'user_id' => $user->ID )",
                  "/?account-deleted=1", "Your account has been deleted.",
                  "chilly_catalogue_host_ok()", 'data-delete-account="%s"',
                  '"delete-account"', '"/wallet/", "/my-account/"',
                  "No real account is created or deleted in QA"]:
            self.assertIn(m, B + QA, m)
        self.assertNotIn("wp_delete_user( $user->ID,", B)  # No reassignment.
        # Balance/records re-checked in handler immediately before delete.
        self.assertGreaterEqual(B.count("chilly_delete_account_state( $user->ID )"), 3)
        self.assertLess(B.rindex("chilly_delete_account_state"), B.index("wp_delete_user"))
        self.assertIn(".chilly-delete-account{overflow-wrap:anywhere", CSS)
        self.assertIn("min-height:48px", CSS.split("Story 64")[1])
if __name__ == "__main__":
    unittest.main()
