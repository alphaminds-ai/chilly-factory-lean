"""Story 84: default WordPress content published (DEF-045)."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-84-default-content.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
BLOCK = P.split("Story 84 (DEF-045): default WordPress content")[1]

class Story84(unittest.TestCase):
    def test_exact_defaults_drafted_once(self):
        self.assertIn("'hello-world' === $slug && 'Hello world!' === $title", BLOCK)
        self.assertIn("'sample-page' === $slug && 'Sample Page' === $title", BLOCK)
        self.assertIn("chilly_catalogue_host_ok()", BLOCK)
        self.assertIn("get_option( 'chilly_default_content_v1' )", BLOCK)
        self.assertIn("'post_status' => 'draft'", BLOCK)
    def test_uncategorized_404(self):
        self.assertIn("is_category( 'uncategorized' )", BLOCK)
        self.assertIn("$wp_query->set_404()", BLOCK)
        self.assertIn("status_header( 404 )", BLOCK)
    def test_edited_content_untouched(self):
        self.assertIn("'publish' === $post->post_status", BLOCK)
        self.assertIn("chilly_default_content_is_default( $slug, $post->post_title )", BLOCK)
    def test_no_deletes(self):
        for banned in ("wp_delete_post", "wp_delete_term", "delete_option",
                       "$_POST", "DB_PASSWORD"):
            self.assertNotIn(banned, BLOCK, banned)
    def test_qa_default_content_clause(self):
        self.assertIn('rec("default-content-404"', QA)
        clause = QA.split("STORY 84")[1].split("STORY 65")[0]
        for route in ("/hello-world/", "/sample-page/", "/category/uncategorized/"):
            self.assertIn(route, clause)
        self.assertIn("DEF-045", STORY)
        self.assertIn("issue #132", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-045")
        self.assertEqual(ids[i - 1], "DEF-044")
        self.assertIn("default-content-404", DEFECTS["defects"][i]["marker"])
if __name__ == "__main__":
    unittest.main()
