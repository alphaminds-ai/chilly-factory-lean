"""Vertical slice downgrade-on-load contract tests (SPEC-63, redeploy proof)."""
import unittest
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wp-content/plugins/example-hello-v2/example-hello-v2.php"
SMOKE = ROOT / "scripts/staging_smoke.mjs"
class TestVerticalSlice(unittest.TestCase):
    def test_migration_framework(self):
        t = PLUGIN.read_text()
        for token in ("EXAMPLE_HELLO_V2_SCHEMA_VERSION", "example_hello_v2_schema_version",
                      "example_hello_v2_marker", "delete_option", "update_option",
                      "plugins_loaded", "data-code-version", "data-stored-version",
                      "data-marker", "esc_attr", "ABSPATH"):
            self.assertIn(token, t)
    def test_smoke_asserts_schema(self):
        t = SMOKE.read_text()
        self.assertIn("schema mismatch/unknown", t)
        self.assertIn("data-v2-hello", t)
        self.assertIn("EXAMPLE_HELLO_V2_SCHEMA_VERSION', 3", PLUGIN.read_text())
if __name__ == "__main__":
    unittest.main()
