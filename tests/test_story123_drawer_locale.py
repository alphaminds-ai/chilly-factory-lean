import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
class Story123(unittest.TestCase):
    def test_locale_honest(self):
        php = (R/"wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
        for n in ("chilly_locale_config","'USD' => array( 'symbol' => '$', 'verified' => true )","'verified' => false","disabled title="):
            self.assertIn(n, php)
    def test_header_controls_css_story126(self):
        css = (R/"wp-content/themes/chilly-vanilla/assets/components.css").read_text()
        # Story 126 superseded the drawer: no menu, controls in header.
        self.assertIn(".chilly-header .wp-block-navigation,", css)
        self.assertIn("chilly-header-controls", css)
        js = (R/"wp-content/themes/chilly-vanilla/assets/locale.js").read_text()
        self.assertIn('"rtl"', js); self.assertIn("Iniciar sesión", js)
if __name__ == "__main__": unittest.main()
