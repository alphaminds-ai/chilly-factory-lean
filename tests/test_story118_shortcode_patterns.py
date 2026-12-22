"""Story 118: pattern shortcodes render (DEF-077)."""
import json, pathlib, sys, unittest
R = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(R / "tools/site-builder-mcp"))
import server  # noqa: E402
PATTERNS = R / "wp-content/themes/chilly-vanilla/patterns"
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story118(unittest.TestCase):
    def test_patterns_echo_allowlisted_shortcodes(self):
        expected = {
            "hero-search.php": "chilly_destination_search",
            "popular-destinations.php": "chilly_popular_destinations",
            "plan-picker.php": "chilly_destination",
        }
        for name, shortcode in expected.items():
            text = (PATTERNS / name).read_text()
            self.assertNotIn("wp:shortcode", text, name)
            self.assertIn(
                f"<!-- wp:html --><?php echo do_shortcode( '[{shortcode}]' ); ?>"
                "<!-- /wp:html -->", text, name)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids[ids.index("DEF-077") - 1], "DEF-076")
    def test_mcp_validator_exact_echo_only(self):
        for path in sorted(PATTERNS.glob("*.php")):
            server.validate_block_markup(
                path.read_text(), "patterns", path.stem)
        head = ("<?php\n/**\n * Title: Hero Search\n"
                " * Slug: chilly-vanilla/hero-search\n */\n?>\n")
        bad = [
            head + "<!-- wp:html --><?php echo do_shortcode( '[evil]' ); ?>"
                   "<!-- /wp:html -->",
            head + "<!-- wp:html --><?php system( 'id' ); ?>"
                   "<!-- /wp:html -->",
            head + "<!-- wp:html --><p>raw</p><!-- /wp:html -->",
            head + "<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->"
                   "<?php echo do_shortcode( '[chilly_destination]' ); ?>",
            head + "<!-- wp:html --><?php echo do_shortcode( "
                   "'[chilly_destination_search]' ); ?><!-- /wp:html -->"
                   "<!-- wp:html --><?php echo do_shortcode( "
                   "'[chilly_popular_destinations]' ); ?>"
                   "<!-- /wp:html -->",
        ]
        for content in bad:
            with self.assertRaises(server.GuardError):
                server.validate_block_markup(
                    content, "patterns", "hero-search")
if __name__ == "__main__":
    unittest.main()
