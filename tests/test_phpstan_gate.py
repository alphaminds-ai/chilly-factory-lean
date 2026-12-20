import json, pathlib, re, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
class TestPhpStanGate(unittest.TestCase):
    def test_composer_pins_phpstan_and_wordpress_extension(self):
        c = json.loads((ROOT/"composer.json").read_text())
        dev = c["require-dev"]
        self.assertRegex(dev.get("phpstan/phpstan",""), r"^\d+\.\d+\.\d+$")
        self.assertRegex(dev.get("szepeviktor/phpstan-wordpress",""), r"^\d+\.\d+\.\d+$")
        self.assertIn("phpstan analyse", c["scripts"].get("phpstan",""))
        self.assertIn("--memory-limit", c["scripts"]["phpstan"])
    def test_config_level6_no_suppression(self):
        cfg = (ROOT/"phpstan.neon.dist").read_text()
        m = re.search(r"level:\s*(\d+)", cfg); self.assertIsNotNone(m)
        self.assertGreaterEqual(int(m.group(1)), 6)
        self.assertIn("wp-content", cfg)
        for bad in ("ignoreErrors", "baseline", "reportUnmatchedIgnoredErrors: false"):
            self.assertNotIn(bad, cfg)
    def test_local_and_actions_run_phpstan_synchronously(self):
        local = (ROOT/"scripts/local_ci.sh").read_text()
        self.assertIn("composer run phpstan", local)
        wf = (ROOT/".github/workflows/ci.yml").read_text()
        php_job = wf
        self.assertIn("composer run phpstan", php_job)
        self.assertNotIn("continue-on-error", php_job)
    def test_no_phpstan_ignore_comments_in_plugins(self):
        for p in (ROOT/"wp-content").rglob("*.php"):
            self.assertNotIn("@phpstan-ignore", p.read_text(), str(p))
if __name__ == "__main__":
    unittest.main()
