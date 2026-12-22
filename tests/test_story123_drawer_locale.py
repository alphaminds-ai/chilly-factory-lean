import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
class Story123(unittest.TestCase):
    def test_locale_honest(self):
        php = (R/"wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
        for n in ("chilly_locale_config","'USD' => true","'AED' => false","disabled title="):
            self.assertIn(n, php)
    def test_drawer_css(self):
        css = (R/"wp-content/themes/chilly-vanilla/assets/components.css").read_text()
        self.assertIn(".chilly-header > .wp-block-buttons, .chilly-drawer-controls { display: none; }", css)
        self.assertIn("chilly-drawer-controls", css)
        js = (R/"wp-content/themes/chilly-vanilla/assets/locale.js").read_text()
        self.assertIn('"rtl"', js); self.assertIn("Obtener eSIM", js)
if __name__ == "__main__": unittest.main()
