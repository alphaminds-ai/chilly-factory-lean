"""Story 80: service problem banner (DEF-041, issue #124).

Shape assertions tie code to contract (repo pattern; PHP syntax
checked separately). Audit basis: Saily 103 had no banner at all.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-80-service-banner.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
BLOCK = P.split("Story 80 (DEF-041): service problem banner")[1].split("Story 81 (DEF-042)")[0]

class Story80(unittest.TestCase):
    def test_off_by_default_no_invented_incident(self):
        self.assertIn("get_option( 'chilly_service_banner', array() )", BLOCK)
        self.assertIn('data-service-banner="off"', BLOCK)
        self.assertIn("$enabled && '' !== $text", BLOCK)
        # No canned incident wording ships in code.
        for banned in ("outage", "downtime", "we are experiencing",
                       "scheduled maintenance"):
            self.assertNotIn(banned, BLOCK.lower(), banned)
    def test_admin_only_nonce_save_fail_closed(self):
        self.assertIn("add_menu_page( 'Service banner', 'Service banner', 'manage_options', 'chilly-service-banner'", BLOCK)
        self.assertIn("check_admin_referer( 'chilly_service_banner_save' )", BLOCK)
        self.assertEqual(BLOCK.count(
            "chilly_service_banner_decision( current_user_can( 'manage_options' ), chilly_catalogue_host_ok() )"), 2)
        self.assertIn("return $can_manage && $host_ok ? 'show' : 'forbidden';", BLOCK)
        self.assertIn("array( 'response' => 403 )", BLOCK)
        self.assertIn("sanitize_text_field( wp_unslash( $_POST['banner_text'] ) )", BLOCK)
        self.assertIn("maxlength=\"280\"", BLOCK)
        self.assertIn("update_option( 'chilly_service_banner', chilly_service_banner_normalize( $raw ), false )", BLOCK)
        # Logged-in admin_post only: no public write surface.
        self.assertIn("add_action( 'admin_post_chilly_service_banner_save'", BLOCK)
        for banned in ("admin_post_nopriv", "wp_ajax", "register_rest_route",
                       "add_shortcode"):
            self.assertNotIn(banned, BLOCK, banned)
    def test_banner_dismissible_session_only(self):
        self.assertIn('data-service-banner="on" role="status" aria-live="polite"', BLOCK)
        self.assertIn("esc_html( $state['text'] )", BLOCK)
        self.assertIn("data-service-banner-dismiss", BLOCK)
        self.assertIn("min-width:44px;min-height:44px", BLOCK)
        self.assertIn("max-width:100vw", BLOCK)
        self.assertIn("sessionStorage.setItem(k", BLOCK)
        self.assertIn("wp_hash( $state['text'] )", BLOCK)
    def test_malformed_state_normalises_off(self):
        self.assertIn("is_array( $raw )", BLOCK)
        self.assertIn("is_string( $raw['text'] ?? null )", BLOCK)
        self.assertIn("mb_substr( $text, 0, 280 )", BLOCK)
    def test_no_cookie_or_money_path(self):
        for banned in ("setcookie", "chilly_cookie", "payment",
                       "provision", "supplier", "DB_PASSWORD"):
            self.assertNotIn(banned, BLOCK, banned)
    def test_qa_locked_and_banner_clause(self):
        self.assertIn('rec("service-banner-locked"', QA)
        self.assertIn('rec("service-banner-state"', QA)
        clause = QA.split("STORY 80")[1].split("STORY 65")[0]
        self.assertIn('adminLockedFetch("/wp-admin/admin.php?page=chilly-service-banner")', clause)
        self.assertIn("adminLocked(serviceBanner", clause)
        self.assertNotIn('go("/wp-admin', clause)
        self.assertIn("data-service-banner-admin", clause)
        self.assertIn("DEF-041", STORY)
        self.assertIn("issue #124", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(len(ids), len(set(ids)))
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-041")
        self.assertEqual(ids[i - 1], "DEF-040")
        entry = DEFECTS["defects"][i]
        self.assertEqual(entry["test"], "tests/test_story80_service_banner.py")
        self.assertIn("service-banner", entry["marker"])
if __name__ == "__main__":
    unittest.main()
