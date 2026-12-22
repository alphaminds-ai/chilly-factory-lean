"""Story 88: about and what-is-eSIM pages (DEF-049)."""
import json, pathlib, re, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-88-about-esim.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
SEG = PHP[PHP.index("'about'"):PHP.index("'support'")]
class Story88(unittest.TestCase):
    def test_parity_pages_created(self):
        self.assertIn("'about'", SEG)
        self.assertIn("'what-is-esim'", SEG)
        self.assertIn("chilly_parity_pages_v3", PHP)
        self.assertNotIn("chilly_parity_pages_v2", PHP)
        fn = PHP[PHP.index("function chilly_parity_pages"):]
        self.assertIn("chilly_catalogue_host_ok()", fn[:200])
        self.assertIn("never overwrite", PHP)
        self.assertIn("get_page_by_path( $slug )", fn)
    def test_what_is_esim_plain_english(self):
        self.assertIn("SIM built into your phone", SEG)
        self.assertIn("no physical card", SEG)
        self.assertIn("scan a QR code", SEG)
        self.assertIn('href="/compatibility/"', SEG)
        self.assertIn('href="/install/"', SEG)
    def test_staging_honesty_no_invented_facts(self):
        self.assertEqual(SEG.count("dry-run"), 2)
        self.assertEqual(SEG.count("takes no payment"), 2)
        self.assertEqual(SEG.count("provisions no eSIM"), 2)
        self.assertNotIn("@", SEG)
        self.assertIsNone(re.search(r"\$|USD|stars|rated|customers|founded", SEG))
    def test_fine_print_decides_and_links(self):
        self.assertIn("fine print decides the data amount", SEG)
        self.assertIn("hotspot sharing is allowed", SEG)
        self.assertIn("fair-use or speed limits", SEG)
        self.assertIn("Unknown is never promised", SEG)
        for href in ('"/shop/"', '"/support/"', '"/what-is-esim/"'):
            self.assertIn("href=" + href, SEG)
        self.assertIn('rec("about-esim-88"', QA)
        self.assertIn("DEF-049", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-049")
        self.assertEqual(ids[i - 1], "DEF-048")
        self.assertIn("about-esim-88", DEFECTS["defects"][i]["marker"])
if __name__ == "__main__":
    unittest.main()
