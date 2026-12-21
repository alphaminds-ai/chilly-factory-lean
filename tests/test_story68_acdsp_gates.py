import copy, importlib.util, json, shutil, subprocess, tempfile, unittest
from datetime import datetime, timezone
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
def load(name, rel):
    s = importlib.util.spec_from_file_location(name, ROOT / rel)
    m = importlib.util.module_from_spec(s); s.loader.exec_module(m); return m
gates = load("gates", "scripts/factory/gates.py")
ds = load("dashboard_snapshot", "scripts/factory/dashboard_snapshot.py")
POLICY = json.loads((ROOT / "policy/gates.json").read_text())
class Story68(unittest.TestCase):
    def test_policy_complete(self):
        self.assertEqual(gates.validate(POLICY), [])
        self.assertEqual([g["id"] for g in POLICY["gates"]], gates.GATE_IDS)
        for g in POLICY["gates"]:
            for k in gates.FIELDS: self.assertTrue(g[k].strip(), (g["id"], k))
    def test_mutations_fail(self):
        for mutate in (lambda d: d["gates"][0].pop("pick"), lambda d: d["gates"].pop(),
                lambda d: d["gates"][3].update(decide="PASS only"),
                lambda d: d.pop("definitions"),
                lambda d: d["decide_rules"].pop("PARK-decision")):
            d = copy.deepcopy(POLICY); mutate(d)
            self.assertTrue(gates.validate(d), mutate)
        # Stale-head PASS and unknown-as-PASS must never decide PASS.
        self.assertEqual(gates.decide("PASS", "abc", "abc"), "PASS")
        self.assertNotEqual(gates.decide("PASS", "old", "abc"), "PASS")
        self.assertNotEqual(gates.decide("unknown", "abc", "abc"), "PASS")
        self.assertNotEqual(gates.decide(None), "PASS")
        self.assertEqual(gates.decide("PASS", "abc", "abc", needs_sohail=True), "PARK-decision")
        self.assertEqual(gates.decide("FAIL", fixable=False), "DISCARD-rewrite")
        self.assertEqual(gates.decide("FAIL"), "FAIL-repair")
    def test_contract_checker(self):
        story = (ROOT / "stories/STORY-68-acdsp-gates.md").read_text()
        self.assertEqual(gates.contract_errors(story), [])
        self.assertTrue(gates.contract_errors(story.replace("- PICK:", "- NEXT:")))
        self.assertTrue(gates.contract_errors("# Story 69\nno section\n"))
        ci = (ROOT / ".github/workflows/ci.yml").read_text()
        self.assertIn("gates.py contract", ci)  # changed contracts only
        self.assertIn("stories/STORY-*.md", ci)
    def test_snapshot_and_dashboard(self):
        run = {"id": 5, "name": "CI", "conclusion": "success",
               "branch": "main", "sha": "abc1234", "url": "u"}
        base = dict(now=datetime(2026, 12, 21, tzinfo=timezone.utc), stories=[],
                    metrics=[], defects=[], prs=[], issues=[], runs=[run],
                    guardrails_text="x", source_head="abc1234", gates_policy=POLICY)
        snap = ds.build_snapshot(**base)
        rows = {g["id"]: g for g in snap["gates_acdsp"]}
        self.assertEqual(len(rows), 12)
        self.assertEqual(rows["ci-anti-gaming"]["decision"], "PASS")
        self.assertEqual(rows["phone-acceptance"]["state"], "unknown")
        self.assertIn("not PASS", rows["reviewer"]["decision"])
        stale = ds.build_snapshot(**{**base, "runs": [{**run, "sha": "old9999"}]})
        self.assertEqual({g["id"]: g for g in stale["gates_acdsp"]}["ci-anti-gaming"]["state"], "unknown")
        none = ds.build_snapshot(now=base["now"], stories=None, metrics=None, defects=None,
            prs=None, issues=None, runs=None, guardrails_text=None, source_head=None)
        self.assertIsNone(none["gates_acdsp"])
        self.assertEqual(none["source_status"]["gates"], "unknown")
        php = shutil.which("php") or str(Path.home() / "workspace/tools/bin/php")
        self.assertTrue(Path(php).exists(), "php required, never skip")
        harness = ("<?php define('ABSPATH','/tmp/');"
                   "function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}"
                   "function esc_attr($s){return htmlspecialchars((string)$s,ENT_QUOTES);}"
                   "function esc_url($s){return (string)$s;}"
                   "function wp_login_url(){return '/wp-login.php';}"
                   "function add_shortcode(...$a){} function add_action(...$a){}"
                   "require $argv[1]; $snap=json_decode(file_get_contents($argv[2]),true);"
                   "echo chilly_factory_dashboard_render($snap,true,$argv[3],$argv[4]);"
                   "echo chilly_factory_dashboard_render($snap,false,$argv[3],$argv[4]);")
        with tempfile.TemporaryDirectory() as td:
            h, j = Path(td) / "h.php", Path(td) / "s.json"
            h.write_text(harness); j.write_text(json.dumps(snap))
            now = str(int(datetime(2026, 12, 21, tzinfo=timezone.utc).timestamp()))
            dash = ROOT / "wp-content/plugins/example-hello-v2/src/FactoryDashboard.php"
            r = subprocess.run([php, str(h), str(dash), str(j), now, "abc1234"],
                               capture_output=True, text=True, timeout=60)
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertIn('data-gates-acdsp="12"', r.stdout)
        self.assertIn("ASK:", r.stdout); self.assertIn("PICK:", r.stdout)
        locked = r.stdout.split('data-factory-dashboard="locked"')[1]
        self.assertNotIn("data-gates-acdsp", locked)
        self.assertNotIn("phone-acceptance", locked)
if __name__ == "__main__": unittest.main()
