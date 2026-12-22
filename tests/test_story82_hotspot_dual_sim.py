"""Story 82: hotspot and dual SIM guide (DEF-043, issue #128)."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
THEME = (R / "wp-content/themes/chilly-lean/functions.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-82-hotspot-dual-sim.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
BLOCK = THEME.split("Story 82 (DEF-043): hotspot and dual SIM guide")[1].split("Story 62: help centre search")[0]

class Story82(unittest.TestCase):
    def test_guide_route_and_help_topic(self):
        self.assertIn("data-hotspot-guide=\"live\"", BLOCK)
        self.assertIn("'hotspot-guide' !== $path", BLOCK)
        self.assertIn("add_action( 'template_redirect', 'chilly_lean_hotspot_page' )", BLOCK)
        self.assertIn("chilly_lean_hotspot_guide() . '</main>'", BLOCK)
        self.assertIn("'/hotspot-guide/'", THEME)
        self.assertIn("hotspot tethering share dual sim", THEME)
        for heading in ("First check your plan", "Turn on hotspot sharing",
                        "Keep your own number with dual SIM"):
            self.assertIn(heading, BLOCK)
    def test_hotspot_depends_on_fine_print(self):
        self.assertIn("Hotspot sharing depends on your plan.", BLOCK)
        self.assertIn("treat that as unknown. Do not assume sharing will work.", BLOCK)
        self.assertIn("fair-use speed in the fine print still applies", BLOCK)
        self.assertIn("whether hotspot sharing is allowed depends on your plan fine print", BLOCK)
        for banned in ("hotspot is included", "unlimited hotspot",
                       "always works", "guaranteed"):
            self.assertNotIn(banned, BLOCK.lower(), banned)
    def test_dual_sim_general_no_invented_facts(self):
        self.assertIn("choose the travel eSIM line for mobile data", BLOCK)
        self.assertIn("home carrier may charge for roaming", BLOCK)
        self.assertIn("this guide cannot state those charges", BLOCK)
        self.assertIn("Menu names vary by phone", BLOCK)
        self.assertIn("home_url( '/install/' )", BLOCK)
        self.assertIn("home_url( '/support/' )", BLOCK)
    def test_no_writes(self):
        for banned in ("update_option", "wp_insert_post", "$_POST",
                       "setcookie", "DB_PASSWORD"):
            self.assertNotIn(banned, BLOCK, banned)
    def test_qa_hotspot_guide_clause(self):
        self.assertIn('rec("hotspot-guide"', QA)
        clause = QA.split("STORY 82")[1].split("STORY 65")[0]
        self.assertIn('go("/hotspot-guide/")', clause)
        self.assertIn("data-hotspot-guide", clause)
        self.assertIn("DEF-043", STORY)
        self.assertIn("issue #128", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-043")
        self.assertEqual(ids[i - 1], "DEF-042")
        self.assertEqual(DEFECTS["defects"][i]["test"],
                         "tests/test_story82_hotspot_dual_sim.py")
        self.assertIn("hotspot-guide", DEFECTS["defects"][i]["marker"])
if __name__ == "__main__":
    unittest.main()
