import json,pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
T=R/"wp-content/themes/chilly-lean"
class Theme(unittest.TestCase):
 def test_files(self):
  for p in ["style.css","theme.json","functions.php","templates/index.html","templates/front-page.html","parts/header.html","parts/footer.html","patterns/hero-search.php","patterns/destinations.php","patterns/how-it-works.php","patterns/questions.php"]:
   self.assertTrue((T/p).exists(),p)
 def test_theme_json_tokens(self):
  d=json.loads((T/"theme.json").read_text()); s=json.dumps(d)
  for c in ["#FFD02E","#101418","#FFFFFF","#E8EEF5"]: self.assertIn(c,s)
  self.assertEqual(d["version"],3)
 def test_native_blocks_only(self):
  s="".join(p.read_text() for p in T.rglob("*") if p.is_file())
  for b in ["wp:group","wp:heading","wp:paragraph","wp:buttons","wp:shortcode","wp:columns","wp:details","wp:navigation","wp:html"]:
   self.assertIn(b,s)
  self.assertNotIn("elementor",s.lower()); self.assertNotIn("saily",s.lower())
 def test_activation_guard(self):
  s=(R/"wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
  self.assertIn("switch_theme",s); self.assertIn("wp_get_theme",s); self.assertIn("chilly-lean",s)
 def test_no_overflow_css(self):
  s=(T/"style.css").read_text(); self.assertIn("overflow-x:hidden",s); self.assertIn("prefers-color-scheme: dark",s); self.assertIn("@media (max-width: 640px)",s)
if __name__=="__main__": unittest.main()
