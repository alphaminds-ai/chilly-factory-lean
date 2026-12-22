"""Story 79: catalogue resync overlap (DEF-040)."""
import json, pathlib, re, unittest
R = pathlib.Path(__file__).resolve().parents[1]
QA = (R / ".github/workflows/qa-uiux.yml").read_text()
DEPLOY = (R / ".github/workflows/staging-deploy.yml").read_text()
PHP = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
SMOKE = (R / "scripts/staging_smoke.mjs").read_text()
QARUN = (R / "qa-uiux/run.mjs").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
STORY = (R / "stories/STORY-79-catalogue-overlap.md").read_text()

def group(text):
    m = re.search(r"group:\s*([A-Za-z0-9_.-]+)", text)
    return m.group(1) if m else None

class Story79(unittest.TestCase):
    def test_qa_and_deploy_share_one_lane(self):
        self.assertEqual(group(DEPLOY), "staging-deploy-test2")
        self.assertEqual(group(QA), group(DEPLOY))
    def test_no_cancel_in_progress(self):
        self.assertIn("cancel-in-progress: false", QA)
        self.assertIn("cancel-in-progress: false", DEPLOY)
        self.assertNotIn("cancel-in-progress: true", QA)
    def test_scheduler_never_spawns_during_active_import(self):
        fn = PHP.split("function chilly_schedule_catalogue_sync", 1)[1]
        fn = fn.split("add_action( 'init', 'chilly_schedule_catalogue_sync'", 1)[0]
        guard = fn.index("chilly_catalogue_derived()['lock_active']")
        self.assertLess(guard, fn.index("wp_schedule_single_event"))
        self.assertLess(guard, fn.index("spawn_cron()"))
        self.assertIn("DEF-040", fn)
    def test_stale_lock_still_schedules_repair(self):
        fn = PHP.split("function chilly_schedule_catalogue_sync", 1)[1]
        self.assertIn("wp_schedule_single_event( time(), 'chilly_catalogue_sync_cron' )", fn)
        self.assertIn("time() - $attempted_at < 60", fn)
    def test_catalogue_clauses_unchanged(self):
        self.assertIn('catalogue.state !== "complete"', SMOKE)
        self.assertIn('c.state === "complete"', QARUN)
        self.assertIn("DEF-040", STORY)
    def test_defect_saved_sorted(self):
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        self.assertEqual(len(ids), len(set(ids)))
        e = DEFECTS["defects"][ids.index("DEF-040")]
        self.assertEqual(e["test"], "tests/test_story79_catalogue_overlap.py")
        self.assertEqual(ids[ids.index("DEF-040") - 1], "DEF-039")
if __name__ == "__main__":
    unittest.main()
