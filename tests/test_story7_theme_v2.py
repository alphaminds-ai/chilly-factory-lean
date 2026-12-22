import json,pathlib,re,unittest
R=pathlib.Path(__file__).resolve().parents[1]
T=R/"wp-content/themes/chilly-lean"
def theme_text():
 return "".join(p.read_text() for p in T.rglob("*") if p.is_file())
class ThemeV2(unittest.TestCase):
 def test_drd_tokens(self):
  d=json.loads((T/"theme.json").read_text()); s=json.dumps(d)
  for c in ["#FFD02E","#101418","#FFFFFF","#F6F7F9","#E6E8EC"]:
   self.assertIn(c,s)
  self.assertNotIn("#0B1F3A",s); self.assertNotIn("#FF6B5B",s)
 def test_no_invented_claims(self):
  s=theme_text()
  for bad in ["190+","200+","SoftBank","KDDI","AT&T","T-Mobile","5G Ready","10 GB","$18","$21","$16","$14"]:
   self.assertNotIn(bad,s)
  self.assertIsNone(re.search(r"\$\d",s),"invented price in theme")
  self.assertIsNone(re.search(r"\d+\s*GB",s),"invented data amount in theme")
 def test_honest_placeholder_and_live_derivation(self):
  s=theme_text()
  self.assertIn("Plans updating",s)
  fn=(T/"functions.php").read_text()
  self.assertIn("chilly_destinations",fn)
  self.assertIn("product_cat",fn); self.assertIn("hide_empty",fn)
  self.assertIn("esc_html",fn); self.assertIn("esc_url",fn)
 def test_logo_consistent(self):
  h=(T/"parts/header.html").read_text(); f=(T/"parts/footer.html").read_text()
  logo='class="chilly-logo"'
  self.assertIn(logo,h); self.assertIn(logo,f)
  self.assertIn("chilly<span>.</span>",h); self.assertIn("chilly<span>.</span>",f)
 def test_mobile_hero_short(self):
  css=(T/"style.css").read_text()
  self.assertIn(".chilly-hero",css)
  m=re.search(r"@media \(max-width: 640px\)\{([^}]*)\}",css)
  self.assertIsNotNone(m)
  hero=(T/"patterns/hero-search.php").read_text()
  self.assertNotIn("chilly-card",hero)
  self.assertIn("chilly_lean_search_form()",hero)  # Story53 search-render: wp:html echo, not wp:shortcode
  self.assertNotIn("wp:shortcode",hero)
 def test_sections_and_native_blocks(self):
  for p in ["patterns/hero-search.php","patterns/destinations.php","patterns/regions.php","patterns/how-it-works.php","patterns/questions.php","patterns/why-cta.php","templates/front-page.html","templates/404.html"]:
   self.assertTrue((T/p).exists(),p)
  s=theme_text()
  for b in ["wp:group","wp:heading","wp:shortcode","wp:details","wp:navigation","wp:html"]:
   self.assertIn(b,s)
  self.assertNotIn("elementor",s.lower()); self.assertNotIn("saily",s.lower())
 def test_yellow_cta_black_text(self):
  css=(T/"style.css").read_text()
  self.assertIn("--chilly-yellow:#FFD02E",css)
  self.assertIn("prefers-color-scheme: dark",css)
  self.assertIn("#0B0F14",css)
 def test_v3_corrections(self):
  css=(T/"style.css").read_text(); s=theme_text()
  self.assertIn(".chilly-hero-card",css); self.assertIn("#EAF3FE",css)
  self.assertIn("assets/hero.svg",css); self.assertTrue((T/"assets/hero.svg").exists())
  self.assertIn("repeat(3,1fr)",css); self.assertIn(".chilly-plan-grid",css)
  self.assertTrue((T/"patterns/destination-picker.php").exists())
  self.assertIn("chilly_plans",(T/"functions.php").read_text())
  self.assertIn("chilly-tabs",s); self.assertIn("Speed and fair use",s)
  hero=(T/"patterns/hero-search.php").read_text(); self.assertIn("chilly-hero-card",hero)
if __name__=="__main__": unittest.main()
