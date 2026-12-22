"""Story 83: Bug Hunter user enumeration repair (DEF-044)."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-83-user-enumeration.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
BLOCK = P.split("Story 83 (DEF-044): Bug Hunter")[1].split("Story 84 (DEF-045)")[0]

class Story83(unittest.TestCase):
    def test_anonymous_rest_users_removed(self):
        self.assertIn("add_filter( 'rest_endpoints', 'chilly_user_enum_rest_endpoints' )", BLOCK)
        self.assertIn("str_starts_with( (string) $route, '/wp/v2/users' )", BLOCK)
        self.assertIn("unset( $endpoints[ $route ] )", BLOCK)
    def test_author_404_avatar_off(self):
        self.assertIn("if ( ! is_author() )", BLOCK)
        self.assertIn("$wp_query->set_404()", BLOCK)
        self.assertIn("status_header( 404 )", BLOCK)
        self.assertIn("add_filter( 'get_avatar', 'chilly_user_enum_no_avatar' )", BLOCK)
        self.assertIn("add_filter( 'get_avatar_url', 'chilly_user_enum_no_avatar' )", BLOCK)
    def test_signed_in_kept_generator_removed(self):
        self.assertIn("if ( is_user_logged_in() )", BLOCK)
        self.assertIn("remove_action( 'wp_head', 'wp_generator' )", BLOCK)
        self.assertIn("woocommerce_generator_tag", BLOCK)
    def test_no_deletes_or_secrets(self):
        for banned in ("delete_user", "wp_delete_user", "DB_PASSWORD",
                       "$_POST", "update_option"):
            self.assertNotIn(banned, BLOCK, banned)
    def test_hosting_files_named_unknown(self):
        self.assertIn("readme.html and license.txt are static hosting", STORY)
        self.assertIn("unknown until the host route is checked", STORY)
    def test_qa_user_enumeration_clause(self):
        self.assertIn('rec("user-enumeration-locked"', QA)
        clause = QA.split("STORY 83")[1].split("STORY 65")[0]
        self.assertIn("/wp-json/wp/v2/users", clause)
        for probe in ("/wp-json/wp/v2/users/me", "/wp-json/wp/v2/users/1",
                      "oembed", "wp-sitemap-users-1.xml"):
            self.assertIn(probe, clause)
        for marker in ("oembed_response_data", "wp_sitemaps_add_provider",
                       "the_generator", "get_avatar_data"):
            self.assertIn(marker, BLOCK)
        self.assertIn("gravatar", clause.lower())
        self.assertIn("DEF-044", STORY)
        self.assertIn("issue #130", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-044")
        self.assertEqual(ids[i - 1], "DEF-043")
        self.assertEqual(DEFECTS["defects"][i]["test"],
                         "tests/test_story83_user_enumeration.py")
        self.assertIn("user-enumeration-locked", DEFECTS["defects"][i]["marker"])
if __name__ == "__main__":
    unittest.main()
