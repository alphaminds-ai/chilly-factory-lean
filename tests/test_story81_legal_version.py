"""Story 81: legal pages version and date (DEF-042, issue #126)."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-81-legal-version.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
BLOCK = P.split("Story 81 (DEF-042): legal pages")[1].split("Story 83 (DEF-044)")[0]
THEME = (R / "wp-content/themes/chilly-lean/functions.php").read_text()

class Story81(unittest.TestCase):
    def test_legal_pages_show_version_and_date(self):
        for slug in ("terms", "privacy-policy", "refund-policy", "cookies"):
            self.assertIn(f"'{slug}'", BLOCK)
        self.assertIn("get_the_modified_date( 'Y-m-d' )", BLOCK)
        self.assertIn('data-legal-version="staging-1"', BLOCK)
        self.assertIn("Version staging-1. Last updated: ", BLOCK)
        self.assertIn("add_filter( 'the_content', 'chilly_legal_version_content', 20 )", BLOCK)
        self.assertIn("is_main_query() || ! in_the_loop() || ! is_page()", BLOCK)
    def test_cookies_date_unknown_plain(self):
        self.assertIn("add_filter( 'do_shortcode_tag', 'chilly_legal_version_cookies', 20, 2 )", BLOCK)
        self.assertIn("chilly_legal_version_line( 'unknown' )", BLOCK)
        self.assertIn("'chilly_cookies' !== $tag", BLOCK)
        # Real /cookies/ route: theme template_redirect calls the
        # renderer directly, so the line must emit there too.
        route = THEME.split("function chilly_lean_cookies_page")[1].split("add_action( 'template_redirect', 'chilly_lean_cookies_page' )")[0]
        self.assertIn("chilly_legal_version_line( 'unknown' )", route)
        self.assertIn("chilly_lean_cookies() . $legal", route)
    def test_malformed_date_unknown_once_only(self):
        self.assertIn(r"preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ? $raw : 'unknown'", BLOCK)
        self.assertIn("str_contains( $content, 'data-legal-version' )", BLOCK)
        self.assertIn("chilly_catalogue_host_ok()", BLOCK)
        self.assertIn("esc_attr( $date )", BLOCK)
        self.assertIn("esc_html( 'Version staging-1.", BLOCK)
    def test_no_writes_or_wording_change(self):
        for banned in ("update_option", "wp_update_post", "wp_insert_post",
                       "delete_option", "$_POST", "$_GET", "$_COOKIE"):
            self.assertNotIn(banned, BLOCK, banned)
    def test_qa_legal_version_clause(self):
        self.assertIn('rec("legal-version"', QA)
        clause = QA.split("STORY 81")[1].split("STORY 65")[0]
        self.assertIn('["/terms/", "/cookies/"]', clause)
        self.assertIn("r = await go(path)", clause)
        self.assertIn("data-legal-version", clause)
        self.assertIn("DEF-042", STORY)
        self.assertIn("issue #126", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        self.assertEqual(len(ids), len(set(ids)))
        i = ids.index("DEF-042")
        self.assertEqual(ids[i - 1], "DEF-041")
        self.assertEqual(DEFECTS["defects"][i]["test"],
                         "tests/test_story81_legal_version.py")
        self.assertIn("legal-version", DEFECTS["defects"][i]["marker"])
if __name__ == "__main__":
    unittest.main()
