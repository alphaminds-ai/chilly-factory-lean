import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
WF = (ROOT / ".github/workflows/staging-deploy.yml").read_text()
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
AGENTS = (ROOT / "AGENTS.md").read_text()
SECRETS = {"TEST2_FTP_HOST", "TEST2_FTP_USERNAME", "TEST2_FTP_PASSWORD",
           "TEST2_FTP_SERVER_DIR", "TEST2_URL"}


class TestStagingDeploy(unittest.TestCase):
    def test_secret_names_only_and_skip_when_absent(self):
        self.assertEqual(set(re.findall(r"secrets\.([A-Z0-9_]+)", WF)),
                         SECRETS)
        self.assertIn("::notice::", WF)
        self.assertIn("skipping staging deploy", WF)
        self.assertIn("deployed=false", WF)
        self.assertRegex(WF, r"push:\s*\n\s+branches: \[main\]")

    def test_ftps_scope_and_smoke_assertions(self):
        self.assertIn("FTP_TLS", WF)
        self.assertIn("prot_p()", WF)
        self.assertIn("example-", WF)
        self.assertIn("chilly-vanilla", WF)
        self.assertNotIn('"chilly-lean"', WF)  # Story 116: old theme parked
        self.assertIn("https://test2.blackbyte.net", WF)
        for banned in ("chilly.red", "test.blackbyte.net", "tandav"):
            self.assertNotIn(banned, WF.replace("test2.blackbyte.net", ""))
            self.assertNotIn(banned, SMOKE)
        for token in ("mobile", "desktop", "light", "dark", "reload",
                      "noindex", "hello"):
            self.assertIn(token, SMOKE.lower())

    def test_actions_sha_pinned_no_persisted_credentials(self):
        uses = re.findall(r"uses:\s*(\S+)", WF)
        self.assertTrue(uses)
        for u in uses:
            self.assertRegex(u, r"@[0-9a-f]{40}$")
        self.assertEqual(WF.count("persist-credentials: false"),
                         WF.count("actions/checkout@"))
        self.assertNotIn("pull_request_target", WF)

    def test_agents_allows_only_test2_and_defines_done(self):
        self.assertIn("ONLY test2.blackbyte.net", AGENTS)
        self.assertIn("merged plus deployed plus smoke", AGENTS)
        self.assertIn("skipped deploy is not Done", AGENTS)
        self.assertIn("ALL tool calls CLI first", AGENTS)
        self.assertIn("MCP requires Sohail or coordinator recorded approval",
                      AGENTS)
        self.assertIn("build a CLI wrapper", AGENTS)
        self.assertIn("Browser is last", AGENTS)
        for svc in ("DirectAdmin", "Cloudflare", "GitHub", "WordPress"):
            self.assertIn(svc, AGENTS)



if __name__ == "__main__":
    unittest.main()
