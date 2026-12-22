"""Story 121: static design checker shared with MCP lane."""
import pathlib, shutil, subprocess, sys, tempfile, unittest
R = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(R / "scripts/factory"))
import design_check  # noqa: E402
class Story121(unittest.TestCase):
    def test_real_theme_passes(self):
        self.assertEqual(design_check.check(R), [])
    def test_bad_fixtures_fail(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp)
            shutil.copytree(R / "wp-content/themes/chilly-vanilla",
                            root / "wp-content/themes/chilly-vanilla")
            css = root / "wp-content/themes/chilly-vanilla/assets/components.css"
            original = css.read_text()
            for bad in (".x{color:#fff}", ".x{color:white}",
                        ".x{color:magenta}", ".x{color:rebeccapurple}",
                        ".x{color:oklch(50% 0.1 20)}",
                        ".x{background:linear-gradient(red,blue)}",
                        ".x{color:var(--chilly-ink, red)}",
                        ".x{border:1px solid red}",
                        ".x{color:hwb(0 0% 0%)}",
                        ".x{color:color(display-p3 1 0 0)}",
                        ".x{background:conic-gradient(red,blue)}",
                        ".x{color:light-dark(red,blue)}",
                        ".x{box-shadow:0 0 99px var(--chilly-ink)}",
                        ".x{color:oklab(50% 0.1 -0.1)}",
                        ".x{BOX-SHADOW:0 0 99px var(--chilly-ink)}"):
                css.write_text(original + bad)
                self.assertTrue(design_check.check(root), bad)
            tpl = root / "wp-content/themes/chilly-vanilla/templates/page.html"
            css.write_text(original)
            tokens = root / "wp-content/themes/chilly-vanilla/assets/tokens.css"
            js = root / "wp-content/themes/chilly-vanilla/assets/theme-toggle.js"
            js_original = js.read_text()
            js.write_text(js_original + "var c='#fff';")
            self.assertTrue(design_check.check(root), "js hex")
            js.write_text(js_original)
            tokens_original = tokens.read_text()
            for bad in (":root{--chilly-shadow-card:0 0 99px red;}",
                        ":root{--chilly-shadow-card:0 0 99px red}",
                        ":root{--chilly-shadow-card /*c*/:0 0 99px red;}",
                        ".x{box-shadow:0 0 99px red;}"):
                tokens.write_text(tokens_original + bad)
                self.assertTrue(design_check.check(root), bad)
            tokens.write_text(tokens_original)
            css.write_text(original + r".x{color:\72 ed}")
            self.assertTrue(design_check.check(root), "css escape")
            css.write_text(original)
            pat = root / "wp-content/themes/chilly-vanilla/patterns/hero-search.php"
            pat_original = pat.read_text()
            pat.write_text(pat_original +
                           '<!-- wp:template-part {"slug":"header"} /-->')
            self.assertTrue(design_check.check(root), "pattern header")
            pat.write_text(pat_original)
            styles = root / "wp-content/themes/chilly-vanilla/styles"
            styles.mkdir(exist_ok=True)
            (styles / "dark.json").write_text('{"styles":{"color":{"background":"#000"}}}')
            self.assertTrue(design_check.check(root), "styles json hex")
            (styles / "dark.json").unlink()
            tpl.write_text(tpl.read_text() +
                           '<!-- wp:template-part {"slug": "header"} /-->')
            self.assertTrue(any("exactly one header" in f
                                for f in design_check.check(root)))
    def test_cli_exit_codes(self):
        ok = subprocess.run([sys.executable,
                             str(R / "scripts/factory/design_check.py"),
                             str(R)], capture_output=True, text=True)
        self.assertEqual(ok.returncode, 0, ok.stdout)
if __name__ == "__main__":
    unittest.main()
