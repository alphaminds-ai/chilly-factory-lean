import json
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DEPLOY = (ROOT / ".github/workflows/staging-deploy.yml").read_text()
QA_WF = (ROOT / ".github/workflows/qa-uiux.yml").read_text()
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
QA = (ROOT / "qa-uiux/run.mjs").read_text()
CONTRACT = (ROOT / "stories/STORY-69-deploy-reliability.md").read_text()
DEFECTS = json.loads((ROOT / "policy/defects.json").read_text())


class TestStory69(unittest.TestCase):
    def test_concurrency_serializes_never_cancels_in_progress(self):
        # Newer deploy/QA queues; never cancels previous smoke into unknown.
        # Story 79 DEF-040: QA shares the deploy lane, so QA and
        # deploy/smoke never overlap on test2 at all.
        for wf, group in ((DEPLOY, "staging-deploy-test2"),
                          (QA_WF, "staging-deploy-test2")):
            self.assertIn(f"group: {group}", wf)
            self.assertIn("cancel-in-progress: false", wf)
            self.assertNotIn("cancel-in-progress: true", wf)

    def test_smoke_bounded_deadline_and_step_timeout_inside_job(self):
        job = re.search(r"^  smoke:\n(.*?)(?=^  \w|\Z)", DEPLOY, re.M | re.S).group(1)
        job_min = int(re.search(r"timeout-minutes: (\d+)", job).group(1))
        step_min = int(re.search(r"Playwright smoke test2.*?\n\s+timeout-minutes: (\d+)",
                                 job, re.S).group(1))
        self.assertLess(step_min, job_min)  # named step fail, not job cancel
        deadline = int(re.search(r"SMOKE_DEADLINE_MS = (\d+) \* 60_000", SMOKE).group(1))
        self.assertLess(deadline, step_min)
        self.assertNotIn("i < 240", SMOKE)  # no per-view silent poll loop
        for token in ("CATALOGUE_WAIT_MS = 300_000", "catalogueWaited",
                      "catalogue poll", "Smoke deadline exceeded"):
            self.assertIn(token, SMOKE)

    def test_retry_only_transient_never_assertions_no_console_whitelist(self):
        for src in (SMOKE, QA):
            self.assertIn("TRANSIENT = new Set([429, 500, 502, 503, 504])", src)
            self.assertIn("navRetry", src)
            self.assertNotRegex(src, r"(?i)whitelist|allowlist|ignore.*console|console.*ignore")
        for token in ('page.on("console"', 'page.on("pageerror"',
                      "console/page errors", "QA_DEADLINE_MS"):
            self.assertIn(token, SMOKE + QA)
        # Marker assertions sit outside the retry wrapper: never retried.
        self.assertNotIn("navRetry", SMOKE.split("hello marker missing or visible")[1]
                         .split("catalogue poll")[0])

    def test_deploy_ensure_fresh_token_per_transient_attempt(self):
        step = DEPLOY.split("deploy-ensure factory dashboard page")[1]
        loop = step.index("for attempt in range(1, 5):")
        # Fresh single-use token minted/uploaded inside every attempt;
        # previous token consumed, expired or overwritten, then deleted.
        self.assertGreater(step.index("secrets.token_hex(32)"), loop)
        self.assertGreater(step.index("ftp.storbinary"), loop)
        for token in ("TRANSIENT = {429, 500, 502, 503, 504}",
                      "time.sleep(backoff)", "ftp.delete(remote)"):
            self.assertIn(token, step)
        # 200 without ready is an assertion failure: raised, not retried.
        self.assertLess(step.index("resp.status == 200"),
                        step.index("resp.status not in TRANSIENT"))
        self.assertNotRegex(step, r"print\([^)]*value")  # token never printed

    def test_contract_acdsp_and_def029(self):
        for token in ("## Ask Check Decide Save Pick", "Story ask:", "- ASK:",
                      "- CHECK:", "- DECIDE:", "- SAVE:", "- PICK:",
                      "policy/gates.json", "Story 69", "DEF-029",
                      "50853760811", "50841200328", "50852031299"):
            self.assertIn(token, CONTRACT)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(len(ids), len(set(ids)))
        d29 = [d for d in DEFECTS["defects"] if d["id"] == "DEF-029"]
        self.assertEqual([d["test"] for d in d29],
                         ["tests/test_story69_deploy_reliability.py"])


if __name__ == "__main__":
    unittest.main()
