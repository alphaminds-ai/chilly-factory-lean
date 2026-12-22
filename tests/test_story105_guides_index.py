"""Story 105: guides index page (DEF-066)."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
FN = (R/"wp-content/themes/chilly-lean/functions.php").read_text()
FOOT = (R/"wp-content/themes/chilly-lean/parts/footer.html").read_text()
QA = (R/"qa-uiux/run.mjs").read_text()
STORY = (R/"stories/STORY-105-guides-index.md").read_text()
DEFECTS = json.loads((R/"policy/defects.json").read_text())
METRICS = (R/"metrics.csv").read_text()
SEG = FN[FN.index("function chilly_lean_guides_index"):FN.index("function chilly_lean_help_search")]
class Story105(unittest.TestCase):
    def test_guides_page_served(self):
        self.assertIn("'guides' !== $path", SEG)
        self.assertIn("data-guides-index=\"live\"", SEG)
        self.assertIn("add_action( 'template_redirect', 'chilly_lean_guides_page' )", SEG)
        self.assertIn('href="/guides/"', FOOT)
    def test_links_only_existing_guides(self):
        for href in ("/what-is-esim/","/compatibility/","/install/","/hotspot-guide/","/support/"):
            self.assertIn(href, SEG)
        self.assertNotIn("http://", SEG); self.assertNotIn("https://", SEG)
        import re as _re
        self.assertEqual(_re.findall(r"'(/[a-z-]+/)'", SEG),
            ["/what-is-esim/","/compatibility/","/install/","/hotspot-guide/","/support/"])
    def test_honesty_no_invented_facts(self):
        self.assertIn("dry-run", SEG)
        self.assertIn("takes no payment", SEG)
        self.assertIn("fine print decides", SEG)
        self.assertNotIn("@", SEG)
    def test_qa_and_defect_and_metrics(self):
        self.assertIn('rec("guides-index-105"', QA)
        self.assertIn("DEF-066", STORY)
        ids=[d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i=ids.index("DEF-066"); self.assertEqual(ids[i-1],"DEF-065")
        self.assertIn("guides-index-105", DEFECTS["defects"][i]["marker"])
        for s in ("story-93","story-94","story-95","story-96","story-98","story-100","story-101","story-102","story-103","story-104"):
            self.assertIn(s, METRICS)
if __name__=="__main__": unittest.main()
