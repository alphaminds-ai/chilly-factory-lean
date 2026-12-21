import importlib.util, json, subprocess, sys, tempfile, unittest
from datetime import datetime, timezone
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
def load(name):
    spec = importlib.util.spec_from_file_location(
        name, ROOT / f"scripts/factory/{name}.py")
    m = importlib.util.module_from_spec(spec); spec.loader.exec_module(m)
    return m
mr = load("metrics_report"); ds = load("dashboard_snapshot")
ROW = dict(story="story-1-a", lead_min="unknown", active_min="unknown",
           wait_min="unknown", tokens="unknown", human_min="unknown",
           first_pass="unknown", rework_rounds="0", gate_catches="0",
           escapes="0")
def row(**kw): return {**ROW, **kw}

class Summarize(unittest.TestCase):
    def test_first_pass_bound_rows_only_invented_excluded(self):
        s = mr.summarize([row(first_pass="yes"),
                          row(story="story-99-invented", first_pass="yes"),
                          row(story="story-2-b", first_pass="no")],
                         {"story-1-a", "story-2-b"})
        self.assertEqual((s["first_pass"]["yes"], s["first_pass"]["no"]), (1, 1))
        self.assertEqual(s["first_pass"]["rate_known"], 0.5)
        self.assertEqual(s["unbound_rows"], ["story-99-invented"])
        self.assertFalse(s["blocking"])

    def test_unknown_never_pass_and_no_measured_total_unknown(self):
        s = mr.summarize([row(), row(story="story-2-b", first_pass="maybe")],
                         {"story-1-a", "story-2-b"})
        self.assertEqual(s["first_pass"]["unknown"], 2)
        self.assertEqual(s["first_pass"]["rate_known"], "unknown")
        for k in ("lead_min", "tokens", "human_min"):
            self.assertEqual(s[k], {"measured": 0, "unknown": 2,
                                    "total": "unknown"})

    def test_measured_totals_sum_measured_only(self):
        s = mr.summarize([row(lead_min="10", tokens="100", human_min="2.5"),
                          row(story="story-2-b", lead_min="-5",
                              tokens="junk", human_min="1")],
                         {"story-1-a", "story-2-b"})
        self.assertEqual(s["lead_min"], {"measured": 1, "unknown": 1,
                                         "total": 10})
        self.assertEqual(s["tokens"]["total"], 100)
        self.assertEqual(s["human_min"]["total"], 3.5)

    def test_duplicate_bound_row_once_conflict_unknown(self):
        s = mr.summarize([row(first_pass="yes"), row(first_pass="no")],
                         {"story-1-a"})
        self.assertEqual(s["duplicate_rows"], ["story-1-a"])
        self.assertEqual(s["first_pass"]["unknown"], 1)
        self.assertEqual(s["rows"], 1)

    def test_missing_source_unknown(self):
        self.assertEqual(mr.summarize(None, None), "unknown")

class Record(unittest.TestCase):
    def test_record_measured_and_unknown(self):
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / "metrics.csv"
            mr.record_row(p, "story-1-a", start=0, end=600, tokens=42)
            mr.record_row(p, "story-2-b")
            lines = p.read_text().splitlines()
            self.assertIn("story-1-a,10.0,unknown,unknown,42,unknown,"
                          "unknown,0,0,0", lines)
            self.assertIn("story-2-b,unknown,unknown,unknown,unknown,"
                          "unknown,unknown,0,0,0", lines)
            with self.assertRaises(ValueError):
                mr.record_row(p, "story-1-a")
            with self.assertRaises(ValueError):
                mr.record_row(p, "story-3-c", first_pass="yes-ish")
            with self.assertRaises(ValueError):
                mr.record_row(p, "story-3-c", tokens=-1)
            with self.assertRaises(ValueError):
                mr.record_row(p, "story-3-c", start=10, end=5)

    def test_slug_injection_rejected_no_forged_rows(self):
        # Reviewer FAIL 7915929316: commas/newlines in the slug forged
        # extra CSV rows/columns. Every malformed slug must raise and
        # write nothing (not even the header).
        bad = ["story-3-c,1,1,1,1,1,yes,0,0,0",
               "story-3-c\nstory-4-forged,1,1,1,1,1,yes,0,0,0",
               "story-3-c\r\nstory-4-forged",
               # Round2 FAILs 7916052938/7916060286: $ matched before
               # a trailing newline, splitting the CSV row and
               # bypassing the duplicate refusal.
               "story-3-c\n", "story-3-c\r", "story-3-c\r\n",
               "story-3-c\n\n", "\nstory-3-c",
               "story-3-c ", " story-3-c", "Story-3-c", "story-3-C",
               "story--c", "story-3", "story-3-", "story-x-c",
               "story-3-c_d", "story-3-c/x", "", None, 3, True]
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / "metrics.csv"
            for slug in bad:
                with self.subTest(slug=slug):
                    with self.assertRaises(ValueError):
                        mr.record_row(p, slug)
            self.assertFalse(p.exists())
            mr.record_row(p, "story-26-metrics-recording")
            self.assertEqual(len(p.read_text().splitlines()), 2)

    def test_trailing_newline_slug_cannot_bypass_duplicate(self):
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / "metrics.csv"
            mr.record_row(p, "story-3-c", first_pass="no")
            before = p.read_text()
            for slug in ("story-3-c\n", "story-3-c\r", "story-3-c\r\n"):
                with self.subTest(slug=slug):
                    with self.assertRaises(ValueError):
                        mr.record_row(p, slug, first_pass="yes",
                                      tokens=999)
            self.assertEqual(p.read_text(), before)

    def test_lead_timestamps_must_be_finite(self):
        # Security FAIL 7916060286: nan/inf start/end were written
        # verbatim as lead_min=nan/inf.
        bad = [float("nan"), float("inf"), float("-inf"),
               "600", "junk", True, False]
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / "metrics.csv"
            for v in bad:
                for kw in (dict(start=v, end=600), dict(start=0, end=v),
                           dict(start=v), dict(end=v)):
                    with self.subTest(value=v, kw=kw):
                        with self.assertRaises(ValueError):
                            mr.record_row(p, "story-3-c", **kw)
            self.assertFalse(p.exists())
            row = mr.record_row(p, "story-3-c", start=0, end=600)
            self.assertIn("story-3-c,10.0,", row)

    def test_counts_must_be_non_negative_ints(self):
        # Reviewer FAIL 7915929316: negative/non-numeric rework,
        # gate_catches and escapes were written verbatim.
        bad = [-1, -100, "1", "0", "junk", "", 1.0, 2.5, True, False,
               None, float("nan")]
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / "metrics.csv"
            for field in ("rework", "gate_catches", "escapes"):
                for v in bad:
                    with self.subTest(field=field, value=v):
                        with self.assertRaises(ValueError):
                            mr.record_row(p, "story-3-c", **{field: v})
            self.assertFalse(p.exists())
            row = mr.record_row(p, "story-3-c", rework=2,
                                gate_catches=3, escapes=1)
            self.assertTrue(row.endswith(",unknown,2,3,1"), row)

    def test_cli_report_only_missing_csv_exit0(self):
        r = subprocess.run([sys.executable,
                            str(ROOT / "scripts/factory/metrics_report.py"),
                            "--csv", "/nonexistent/metrics.csv"],
                           capture_output=True, text=True)
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertEqual(json.loads(r.stdout)["metrics"], "unknown")

class Dashboard(unittest.TestCase):
    def test_snapshot_carries_summary_and_green_guardrail(self):
        s = ds.build_snapshot(
            now=datetime(2026, 12, 21, tzinfo=timezone.utc),
            stories=[{"slug": "story-1-a", "story": 1, "file": "stories/STORY-1-a.md",
                      "title": "t", "approved": True, "risk": "standard"}],
            metrics=[row(first_pass="yes", tokens="7")], defects=[],
            prs=[], issues=[], runs=[],
            guardrails_text=(ROOT / "AGENTS.md").read_text(),
            source_head="abc1234")
        ms = s["async"]["metrics_summary"]
        self.assertEqual(ms["first_pass"]["yes"], 1)
        self.assertEqual(ms["tokens"]["total"], 7)
        self.assertEqual(s["guardrails"]["auto_approve"], "ON")
        php = (ROOT / "wp-content/plugins/example-hello-v2/src/"
               "FactoryDashboard.php").read_text()
        self.assertIn("metrics_summary", php)
        self.assertIn("first-pass", php.lower())

if __name__ == "__main__":
    unittest.main()
