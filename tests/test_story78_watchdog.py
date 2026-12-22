"""Story 78: idle-line watchdog (DEF-039)."""
import importlib.util, json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("watchdog", R/"scripts/factory/watchdog.py")
W = importlib.util.module_from_spec(spec); spec.loader.exec_module(W)
GATES = json.loads((R/"policy/gates.json").read_text())
DEFECTS = json.loads((R/"policy/defects.json").read_text())
STORY = (R/"stories/STORY-78-watchdog-idle.md").read_text()
class Story78(unittest.TestCase):
    def test_idle_with_ready_work_starts_lane(self):
        self.assertEqual(W.decide(0, False, 3)[0], "start-next-lane")
    def test_active_lane_reports_progress(self):
        self.assertEqual(W.decide(0, True, 3)[0], "report-progress")
        self.assertEqual(W.decide(1, False, 3)[0], "report-progress")
    def test_idle_no_ready_is_defect_not_fine(self):
        self.assertEqual(W.decide(0, False, 0)[0], "raise-defect")
    def test_unknown_never_pass(self):
        for args in [(None,False,1),(0,None,1),(0,False,None)]:
            self.assertEqual(W.decide(*args)[0], "raise-defect")
    def test_policy_and_defect_saved(self):
        self.assertIn("watchdog", json.dumps(GATES).lower())
        self.assertIn("start-next-lane", json.dumps(GATES))
        ids=[d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids)); self.assertIn("DEF-039", ids)
        e=DEFECTS["defects"][ids.index("DEF-039")]
        self.assertEqual(e["test"], "tests/test_story78_watchdog.py")
        self.assertIn("DEF-039", STORY); self.assertIn("watchdog", STORY.lower())
if __name__ == "__main__": unittest.main()
