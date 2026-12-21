import importlib.util, json, shutil, subprocess, tempfile, unittest
from datetime import datetime, timezone
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location(
    "dashboard_snapshot", ROOT / "scripts/factory/dashboard_snapshot.py")
ds = importlib.util.module_from_spec(spec); spec.loader.exec_module(ds)
NOW = datetime(2026, 12, 21, 5, 0, tzinfo=timezone.utc)

def snap(**kw):
    base = dict(stories=[], metrics=[], defects=[], prs=[], issues=[],
                runs=[], guardrails_text="Auto-approve OFF. Dry-run ON. "
                "Version 1 paused. Live parked.", source_head="abc1234")
    base.update(kw)
    return ds.build_snapshot(now=NOW, **base)

def story(n, text):
    return ds.parse_story_file(f"STORY-{n}-x.md", text)

class QueueDerivation(unittest.TestCase):
    def test_strict_approval_parsing_traps(self):
        ok = story(25, "# Story 25\nApproval: Sohail approved Batch A 2026-12-21.\nRisk: standard.\n")
        self.assertTrue(ok["approved"]); self.assertEqual(ok["risk"], "standard")
        for trap in ["# S\nEvidence: policy-approved label required before merge.\nRisk: high.\n",
                     "# S\nDesign approved by the team, compare vs approved tokens.\nRisk: standard.\n",
                     "# S\nApproval bound to exact head before merge.\nRisk: high.\n"]:
            self.assertFalse(story(9, trap)["approved"], trap)
        self.assertEqual(story(9, "# S\nNo risk line.\n")["risk"], "unknown")

    def test_states_distinct_from_real_records(self):
        stories = [
            story(25, "# Story 25 queue\nApproval: Sohail batch.\nRisk: standard.\n"),
            story(26, "# Story 26 metrics\nRisk: high (gates).\n"),
            story(27, "# Story 27 shots\nApproved: Sohail 2026-12-21.\nRisk: high.\n"),
            story(28, "# Story 28 refresh\nApproved batch: Sohail 2026-12-21.\nRisk: standard.\n"),
            story(29, "# Story 29 done\nApproved: Sohail 2026-12-21.\nRisk: standard.\n"),
        ]
        s = snap(stories=stories,
                 prs=[{"number": 70, "title": "Story 27 shots", "sha": "def5678",
                       "head": "agent/story27", "labels": []}],
                 issues=[{"number": 71, "title": "Story 28 blocked on supplier",
                          "labels": ["blocked"]}],
                 metrics=[{"story": "story-29-x", "tokens": "unknown"}])
        q = {i["story"]: i for i in s["approval_queue"]["items"]}
        self.assertEqual(q[25]["state"], "approved")
        self.assertEqual(q[26]["state"], "awaiting-approval")
        self.assertEqual(q[27]["state"], "active")
        self.assertIn("needs Sohail policy approval, exact head def5678", q[27]["flag"])
        self.assertEqual(q[28]["state"], "blocked")
        self.assertEqual(q[29]["state"], "done")
        self.assertIn("deploy/smoke not proven", q[29]["trace"])
        self.assertEqual(s["approval_queue"]["awaiting"], [26, 27])
        for i in q.values():
            self.assertIn("stories/STORY-", i["trace"])

    def test_done_outranks_missing_approval_record(self):
        s = snap(stories=[story(1, "# Story 1\nRisk: standard.\n")],
                 metrics=[{"story": "story-1-x", "tokens": "unknown"}])
        item = s["approval_queue"]["items"][0]
        self.assertEqual(item["state"], "done")
        self.assertEqual(s["approval_queue"]["awaiting"], [])

    def test_policy_label_and_unknown_risk_and_labels(self):
        stories = [story(30, "# Story 30\nApproved: Sohail.\nRisk: high.\n"),
                   story(31, "# Story 31\nApproved: Sohail.\n")]
        s = snap(stories=stories, prs=[
            {"number": 80, "title": "Story 30", "sha": "aaa1111",
             "head": "agent/story30", "labels": ["policy-approved"]},
            {"number": 81, "title": "Story 31", "sha": "bbb2222",
             "head": "agent/story31", "labels": None}])
        q = {i["story"]: i for i in s["approval_queue"]["items"]}
        self.assertNotIn("needs Sohail policy approval", q[30]["flag"])
        self.assertIn("exact-head binding unknown", q[30]["flag"])
        self.assertIn("needs Sohail policy approval, exact head bbb2222", q[31]["flag"])
        self.assertEqual(q[31]["risk"], "unknown")

    def test_missing_source_queue_unknown_never_empty_or_pass(self):
        for kw in [dict(stories=None), dict(prs=None), dict(issues=None)]:
            s = snap(**kw)
            self.assertIsNone(s["approval_queue"]["items"], kw)
            self.assertNotIn("PASS", json.dumps(s["approval_queue"]))

try:
    from tests.test_story22_dashboard import PHP_HARNESS
except ImportError:
    from test_story22_dashboard import PHP_HARNESS

class QueueRender(unittest.TestCase):
    def render(self, snapshot, can=1, deployed="abc1234"):
        php = shutil.which("php") or str(Path.home() / "workspace/tools/bin/php")
        self.assertTrue(Path(php).exists(), "php required, never skip")
        with tempfile.TemporaryDirectory() as td:
            h, j = Path(td)/"h.php", Path(td)/"s.json"
            h.write_text(PHP_HARNESS); j.write_text(json.dumps(snapshot))
            out = subprocess.run([php, str(h),
                str(ROOT/"wp-content/plugins/example-hello-v2/src/FactoryDashboard.php"),
                str(j), str(can), "1797829200", deployed],
                capture_output=True, text=True, timeout=60)
            self.assertEqual(out.returncode, 0, out.stderr)
            return out.stdout

    def base(self):
        s = snap(stories=[story(26, "# Story 26 metrics\nRisk: high (gates).\n")],
                 prs=[{"number": 70, "title": "Story 26 metrics", "sha": "def5678",
                       "head": "agent/story26", "labels": []}])
        s["generated_at"] = "2026-12-21T04:30:00+00:00"
        return s

    def test_queue_rendered_read_only_no_approve_control(self):
        html = self.render(self.base())
        self.assertIn('data-factory-panel="approval"', html)
        self.assertIn("Awaiting approval", html)
        self.assertIn("needs Sohail policy approval, exact head def5678", html)
        self.assertIn("approval happens outside the dashboard", html)
        self.assertNotIn("<form", html); self.assertNotIn("data-approve", html)
        self.assertNotIn(">Approve<", html)

    def test_locked_and_unknown_and_stale(self):
        html = self.render(self.base(), can=0)
        self.assertNotIn("approval", html.lower().replace("admin-only", ""))
        s = snap(stories=None); s["generated_at"] = "2026-12-21T04:30:00+00:00"
        html = self.render(s)
        self.assertIn("approval queue unknown", html.lower())
        self.assertNotIn("Awaiting approval (0)", html)
        s = self.base(); s["generated_at"] = "2026-12-20T00:00:00+00:00"
        self.assertIn("STALE", self.render(s).split('data-factory-panel="approval"')[1])

    def test_contract_and_smoke_clause(self):
        c = (ROOT/"stories/STORY-25-approval-queue.md").read_text()
        self.assertIn("Batch A stories 24-27", c)
        self.assertIn("approving from the dashboard", c)
        smoke = (ROOT/"scripts/staging_smoke.mjs").read_text()
        self.assertIn("approval", smoke.split("Story 22")[1].lower())

if __name__ == "__main__":
    unittest.main()
