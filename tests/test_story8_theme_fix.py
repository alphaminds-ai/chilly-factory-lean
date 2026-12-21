import pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
T=R/"wp-content/themes/chilly-lean"
class ThemeFix(unittest.TestCase):
 def test_stylesheet_and_toggle_enqueued(self):
  fn=(T/"functions.php").read_text()
  self.assertIn("wp_enqueue_style",fn)
  self.assertIn("get_stylesheet_uri",fn)
  self.assertIn("wp_enqueue_script",fn)
  self.assertIn("theme-toggle.js",fn)
  self.assertTrue((T/"assets/theme-toggle.js").exists())
 def test_toggle_persisted_no_flash(self):
  fn=(T/"functions.php").read_text(); js=(T/"assets/theme-toggle.js").read_text()
  self.assertIn("data-theme",fn); self.assertIn("localStorage",fn)
  self.assertIn("prefers-color-scheme",fn)
  self.assertIn("chilly-theme",js); self.assertIn("aria-pressed",js)
  css=(T/"style.css").read_text()
  self.assertIn('[data-theme="dark"]',css)
 def test_header_explicit_nav_toggle_no_auto_pages(self):
  h=(T/"parts/header.html").read_text(); f=(T/"parts/footer.html").read_text()
  for s in ["Destinations","How it works","Help centre","chilly-theme-toggle"]:
   self.assertIn(s,h)
  self.assertIn("wp:navigation-link",h)
  for bad in ["Sample Page","V2 Hello"]:
   self.assertNotIn(bad,h); self.assertNotIn(bad,f)
  # navigation must carry explicit links, never bare auto page-list
  self.assertNotIn('wp:navigation {"overlayMenu":"mobile","ariaLabel":"Primary"} /',h)
 def test_hero_card_pill_search_css(self):
  css=(T/"style.css").read_text()
  for s in [".chilly-hero-card","border-radius:28px","assets/hero.svg",
            ".chilly-search-pill",".chilly-tabs .is-active",
            ".chilly-eyebrow",".chilly-chip"]:
   self.assertIn(s,css)
 def test_smoke_compares_computed_styles_and_toggle(self):
  s=(R/"scripts/staging_smoke.mjs").read_text()
  for k in ["chilly-theme-toggle","data-theme","Sample Page","V2 Hello",
            "getComputedStyle","localStorage",
            # Story53 regression: hero pill replaced wp-block search wrapper;
            # smoke must measure the pill, threshold unchanged (>=28).
            'g(".chilly-search-pill")',"wrapRadius < 28"]:
   self.assertIn(k,s)
  self.assertNotIn(".wp-block-search__inside-wrapper",s)
if __name__=="__main__": unittest.main()
