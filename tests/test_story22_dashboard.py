import json, unittest
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
class Dashboard(unittest.TestCase):
    def test_contract_and_snapshot(self):
        self.assertIn("Sohail 2026-12-21", (ROOT/"stories/STORY-22-factory-dashboard.md").read_text())
        snap = json.loads((ROOT/"wp-content/plugins/example-hello-v2/data/factory-status.json").read_text())
        self.assertEqual([s["id"] for s in snap["stages"]], ["contract","build","ci","review","staging"])
        self.assertIn("generated_at", snap); self.assertIn("dead_letter", snap["remediation"])
        self.assertEqual(snap["guardrails"]["auto_approve"], "OFF")
    def test_admin_only_toggle(self):
        php = (ROOT/"wp-content/plugins/example-hello-v2/src/FactoryDashboard.php").read_text()
        for needle in ["manage_options", "data-factory-dashboard=\"locked\"",
                       "Synchronous", "Asynchronous", "Remediation / dead-letter",
                       "aria-pressed", "chilly_factory_dashboard"]:
            self.assertIn(needle, php)
        js = (ROOT/"wp-content/plugins/example-hello-v2/assets/factory-dashboard.js").read_text()
        self.assertIn("data-factory-panel", js)
        main=(ROOT/"wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
        self.assertIn("FactoryDashboard.php", main)
        self.assertIn("STALE", php)
if __name__ == "__main__": unittest.main()
