"""Story 93: lean truth repair (DEF-054)."""
import csv
import importlib.util
import json
import pathlib
import unittest

R = pathlib.Path(__file__).resolve().parents[1]
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-93-lean-truth.md").read_text()
GATES = json.loads((R / "policy/gates.json").read_text())
DEFECTS = json.loads((R / "policy/defects.json").read_text())
METRICS = {r["story"]: r for r in csv.DictReader(
    (R / "metrics.csv").read_text().splitlines())}
spec = importlib.util.spec_from_file_location(
    "metering", R / "scripts/factory/metering.py")
M = importlib.util.module_from_spec(spec)
spec.loader.exec_module(M)


class Story93(unittest.TestCase):
    def test_logo_marks_counted_per_element_not_deduped(self):
        self.assertIn("out.logoMarkCount = marks.length", QA)
        self.assertIn("out.logoMarkCount >= 2", QA)
        self.assertIn("marks.every(m =>", QA)
        self.assertIn("s.color !== s.backgroundColor", QA)
        self.assertIn('s.backgroundColor !== "rgba(0, 0, 0, 0)"', QA)
        logo_block = QA[QA.index("const marks ="):QA.index("const footers =")]
        self.assertNotIn("new Set", logo_block)
        self.assertIn("a11y89.logoMarkVisible === true", QA)
        self.assertIn("JSON.stringify(a11y89).slice(0, 1000)", QA)

    def test_metering_from_github_timestamps_only(self):
        rec = {"story": "story-87-search-fuzzy",
               "issue_created_at": "2026-12-22T06:01:33Z",
               "pr_created_at": "2026-12-22T06:04:04Z",
               "merged_at": "2026-12-22T06:10:56Z",
               "verdicts": [{"verdict": "FAIL", "head": "af3f715"},
                            {"verdict": "FAIL", "head": "af3f715"},
                            {"verdict": "PASS", "head": "a6a4329"}]}
        r = M.row(rec)
        self.assertEqual(r["lead_min"], 9.38)
        self.assertEqual(r["lead_basis"], "issue-to-merge")
        self.assertEqual((r["first_pass"], r["rework_rounds"],
                          r["gate_catches"]), ("no", 1, 2))
        self.assertEqual((r["tokens"], r["human_min"]),
                         ("unknown", "unknown"))
        no_issue = dict(rec, issue_created_at=None, verdicts=[])
        r2 = M.row(no_issue)
        self.assertEqual(r2["lead_basis"], "pr-to-merge")
        self.assertEqual(r2["first_pass"], "yes")

    def test_metrics_rows_86_to_92_truthful(self):
        expected = {
            "story-86-terms-refund": ("12.43", "yes", "0", "0"),
            "story-87-search-fuzzy": ("9.38", "no", "1", "2"),
            "story-88-about-esim": ("19.1", "yes", "0", "0"),
            "story-89-accessibility": ("19.92", "no", "1", "1"),
            "story-90-accessibility-skip-link": ("7.57", "yes", "0", "0"),
            "story-91-logo-mark": ("8.72", "yes", "0", "0"),
            "story-92-chatbot-plugin": ("18.1", "no", "1", "1"),
        }
        for slug, want in expected.items():
            row = METRICS[slug]
            got = (row["lead_min"], row["first_pass"],
                   row["rework_rounds"], row["gate_catches"])
            self.assertEqual(got, want, slug)
            self.assertEqual(row["tokens"], "unknown", slug)
            self.assertEqual(row["human_min"], "unknown", slug)
        self.assertIn("tokens unknown", STORY)
        self.assertIn("human minutes unknown", STORY)

    def test_watchdog_rule_in_policy_cron_unknown(self):
        rule = GATES["rule"]
        self.assertIn("Watchdog DEF-039", rule)
        self.assertIn("start-next-lane", rule)
        self.assertIn("hourly cron body in repo: unknown", STORY)
        self.assertIn("Required hourly cron text:", STORY)
        self.assertIn("never only report idle", STORY)
        self.assertNotIn("cron applied", STORY.lower().replace(
            "not claim the cron applied", ""))

    def test_first_pass_checklist_in_policy_and_defect(self):
        rule = GATES["rule"].lower()
        for needle in ("story ask anchor", "ac dsp", "no html",
                       "old tests", "version bump", "phpstan",
                       "qa detail not truncated", "ssrf",
                       "visibility", "consent"):
            self.assertIn(needle.replace("ac dsp", "acdsp"), rule)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-054")
        self.assertEqual(ids[i - 1], "DEF-053")
        entry = DEFECTS["defects"][i]
        self.assertEqual(entry["test"],
                         "tests/test_story93_lean_truth.py")
        self.assertIn("accessibility-89", entry["marker"])
        self.assertIn("checklist", entry["clause"].lower())

    def test_plugin_split_plan_no_refactor(self):
        for needle in ("chilly-chatbot", "catalogue", "account/login",
                       "support", "dashboard/ops", "commerce dry-run",
                       "example-hello", "scaffold removal candidate",
                       "No refactor in this story"):
            self.assertIn(needle, STORY)
        self.assertIn("DEF-054", STORY)
        self.assertIn("Story 93", STORY)


if __name__ == "__main__":
    unittest.main()
