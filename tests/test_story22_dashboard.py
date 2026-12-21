import importlib.util, json, shutil, subprocess, tempfile, unittest
from datetime import datetime, timezone
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location(
    "dashboard_snapshot", ROOT / "scripts/factory/dashboard_snapshot.py")
ds = importlib.util.module_from_spec(spec); spec.loader.exec_module(ds)
NOW = datetime(2026, 12, 21, 5, 0, tzinfo=timezone.utc)

def snap(**kw):
    base = dict(stories=None, metrics=None, defects=None, prs=None,
                issues=None, runs=None, guardrails_text=None, source_head=None)
    base.update(kw)
    return ds.build_snapshot(now=NOW, **base)

class SnapshotBehaviour(unittest.TestCase):
    def test_missing_sources_are_unknown_never_false_certainty(self):
        s = snap(); blob = json.dumps(s)
        for false in ["No open pull request", "Queue empty", "No blocker recorded"]:
            self.assertNotIn(false, blob)
        self.assertEqual(s["source_status"]["prs"], "unknown")
        self.assertEqual(s["source_status"]["runs"], "unknown")
        self.assertIsNone(s["remediation"]["dead_letter"])
        self.assertEqual(s["async"]["metrics_rows"], "unknown")
        for stage in s["stages"]:
            self.assertTrue(stage["trace"], stage["id"])
            self.assertIn("unknown", json.dumps(stage).lower(), stage["id"])
        self.assertTrue(s["async"]["trace"]); self.assertTrue(s["remediation"]["trace"])

    def test_guardrails_parsed_from_source_not_hardcoded(self):
        self.assertEqual(set(snap()["guardrails"].values()), {"unknown"})
        g = snap(guardrails_text="Auto-approve OFF. Dry-run ON: x. "
                 "Version 1 paused/untouched. Live parked.")["guardrails"]
        self.assertEqual(g["auto_approve"], "OFF"); self.assertEqual(g["dry_run"], "ON")
        self.assertEqual(g["version1"], "paused"); self.assertEqual(g["live"], "parked")
        g2 = snap(guardrails_text="Auto-approve ON. Dry-run OFF.")["guardrails"]
        self.assertNotEqual(g2["auto_approve"], "OFF")

    def test_dead_letter_unknown_without_error_evidence(self):
        runs = [{"id": 7, "name": "CI", "status": "completed",
                 "conclusion": "failure", "branch": "main", "sha": "abc1234",
                 "url": "https://github.com/x/actions/runs/7"}]
        d = snap(runs=runs)["remediation"]["dead_letter"][0]
        self.assertEqual(d["classification"], "unknown")
        self.assertEqual(d["attempts"], "unknown")
        self.assertEqual(d["action"], "escalate"); self.assertFalse(d["auto_merge"])
        self.assertIn("7", d["trace"]); self.assertIn("abc1234", d["trace"])

    def test_known_sources_trace_per_panel(self):
        s = snap(stories=["STORY-1.md"], metrics=[{"tokens": "unknown"}],
                 defects=[{"id": "D1", "name": "x", "clause": "y"}],
                 prs=[], issues=[], runs=[], source_head="abc1234")
        self.assertEqual(s["source_head"], "abc1234")
        self.assertEqual(s["remediation"]["dead_letter"], [])
        self.assertIn("metrics.csv", json.dumps(s["async"]["trace"]))

PHP_HARNESS = r"""
<?php
define('ABSPATH', '/tmp/');
function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_attr($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_url($s){return (string)$s;}
function wp_login_url(){return '/wp-login.php';}
function current_user_can($c){return $GLOBALS['can'];}
function plugins_url($p,$f){return '/plugins/'.$p;}
function wp_enqueue_style(...$a){}
function wp_enqueue_script(...$a){}
function add_shortcode($n,$f){$GLOBALS['shortcode']=$n;}
function add_action(...$a){$GLOBALS['actions'][]=$a[1] ?? '';}
require $argv[1];
$snap=json_decode(file_get_contents($argv[2]),true);
echo chilly_factory_dashboard_render($snap, (bool)$argv[3], (int)$argv[4], $argv[5] ?: null);
"""

class RenderBehaviour(unittest.TestCase):
    def render(self, snapshot, can=1, now=1797829200, deployed=""):
        php = shutil.which("php") or str(Path.home() / "workspace/tools/bin/php")
        self.assertTrue(Path(php).exists(), "php required, never skip")
        with tempfile.TemporaryDirectory() as td:
            h, j = Path(td)/"h.php", Path(td)/"s.json"
            h.write_text(PHP_HARNESS); j.write_text(json.dumps(snapshot))
            out = subprocess.run([php, str(h),
                str(ROOT/"wp-content/plugins/example-hello-v2/src/FactoryDashboard.php"),
                str(j), str(can), str(now), deployed],
                capture_output=True, text=True, timeout=60)
            self.assertEqual(out.returncode, 0, out.stderr)
            return out.stdout

    def base(self, generated="2026-12-21T04:30:00+00:00", head="abc1234"):
        s = snap(stories=[], metrics=[], defects=[], prs=[], issues=[], runs=[],
                 guardrails_text="Auto-approve OFF. Dry-run ON. Version 1 paused. Live parked.",
                 source_head=head,
                 gates_policy=json.loads((ROOT / "policy/gates.json").read_text()))
        s["generated_at"] = generated
        return s

    def test_lockout_shows_no_pipeline_data(self):
        html = self.render(self.base(), can=0)
        self.assertIn('data-factory-dashboard="locked"', html)
        self.assertNotIn("Synchronous", html); self.assertNotIn("abc1234", html)

    def test_stale_missing_and_superseded(self):
        self.assertIn('data-stale="0"', self.render(self.base(), deployed="abc1234"))
        self.assertIn('data-stale="1"', self.render(
            self.base(generated="2026-12-20T00:00:00+00:00"), deployed="abc1234"))
        s = self.base(); del s["generated_at"]
        html = self.render(s, deployed="abc1234")
        self.assertIn('data-stale="1"', html); self.assertIn("unknown", html.lower())
        html = self.render(self.base(), deployed="def5678")
        self.assertIn('data-stale="1"', html); self.assertIn("STALE", html)
        html = self.render(self.base(), deployed="")
        self.assertIn("deployed head unknown", html.lower())

    def test_unknown_sources_render_unknown(self):
        html = self.render(snap(), deployed="")
        self.assertIn("unknown", html.lower())
        self.assertNotIn("Queue empty", html)
        self.assertNotIn("Dead-letter queue empty", html)

    def test_toggle_js_behaviour(self):
        node = shutil.which("node"); self.assertTrue(node, "node required")
        js = (ROOT/"wp-content/plugins/example-hello-v2/assets/factory-dashboard.js").read_text()
        script = """
const mk=(v)=>({dataset:{factoryView:v},attrs:{},hidden:false,
 setAttribute(k,val){this.attrs[k]=val;},addEventListener(e,f){this.click=f;}});
const btns=['sync','async','remediation'].map(mk);
const panels=['sync','async','remediation'].map(v=>({dataset:{factoryPanel:v},hidden:v!=='sync'}));
global.document={querySelectorAll:(s)=>s.includes('view')?btns:panels};
""" + js + """
btns[2].click();
const ok=btns[2].attrs['aria-pressed']==='true'&&btns[0].attrs['aria-pressed']==='false'
 &&panels[2].hidden===false&&panels[0].hidden===true&&panels[1].hidden===true;
btns[1].click();
const ok2=panels[1].hidden===false&&panels[2].hidden===true;
console.log(ok&&ok2?'TOGGLE-OK':'TOGGLE-FAIL');"""
        out = subprocess.run([node, "-e", script], capture_output=True, text=True, timeout=60)
        self.assertIn("TOGGLE-OK", out.stdout, out.stderr)

    def test_data_dir_not_web_readable_and_page_gated(self):
        ht = (ROOT/"wp-content/plugins/example-hello-v2/data/.htaccess").read_text()
        self.assertIn("Require all denied", ht)
        php = (ROOT/"wp-content/plugins/example-hello-v2/src/FactoryDashboard.php").read_text()
        self.assertIn("test2.blackbyte.net", php)
        page_fn = php.split("chilly_factory_dashboard_page")[1]
        self.assertIn("manage_options", page_fn)

    def test_admin_page_and_contract(self):
        php = (ROOT/"wp-content/plugins/example-hello-v2/src/FactoryDashboard.php").read_text()
        self.assertIn("factory-dashboard", php)
        self.assertIn("'private'", php)
        self.assertIn("Sohail 2026-12-21",
                      (ROOT/"stories/STORY-22-factory-dashboard.md").read_text())

if __name__ == "__main__":
    unittest.main()
