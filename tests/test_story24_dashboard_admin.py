import json, shutil, subprocess, tempfile, unittest
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
PHP = ROOT / "wp-content/plugins/example-hello-v2/src/FactoryDashboard.php"
HARNESS = r"""<?php
define('ABSPATH', '/tmp/'); define('OBJECT', 'OBJECT');
$cfg = json_decode(file_get_contents($argv[2]), true);
$_SERVER['HTTP_HOST'] = $cfg['host'];
$GLOBALS['can'] = $cfg['can']; $GLOBALS['calls'] = []; $GLOBALS['nodes'] = [];
$GLOBALS['page'] = $cfg['page'] ? (object) $cfg['page'] : null;
function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_attr($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_url($s){return (string)$s;}
function wp_login_url(){return '/wp-login.php';}
function home_url($p='/'){return 'https://test2.blackbyte.net'.$p;}
function current_user_can($c){return $GLOBALS['can'];}
function plugins_url($p,$f){return '/plugins/'.$p;}
function wp_enqueue_style(...$a){} function wp_enqueue_script(...$a){}
function add_shortcode($n,$f){$GLOBALS['calls'][]=['shortcode',$n];}
function add_action(...$a){$GLOBALS['calls'][]=['action',$a[0],$a[1] ?? ''];}
function get_page_by_path($s,$o=null,$t=null){$GLOBALS['calls'][]=['lookup',$s,$t];return $GLOBALS['page'];}
function wp_insert_post($a){$GLOBALS['calls'][]=['insert',$a];return 99;}
function wp_update_post($a){$GLOBALS['calls'][]=['update',$a];return $a['ID'];}
class WP_Admin_Bar { public function add_node($n){$GLOBALS['nodes'][]=$n;} }
require $argv[1];
$mode = $cfg['mode']; $out = '';
if ($mode === 'ensure') { chilly_factory_dashboard_page(); }
elseif ($mode === 'marker') { ob_start(); chilly_factory_dashboard_marker(); $out = ob_get_clean(); }
elseif ($mode === 'adminbar') {
    $bar = new WP_Admin_Bar();
    chilly_factory_dashboard_admin_bar($bar);
} elseif ($mode === 'render') {
    $out = chilly_factory_dashboard_render($cfg['snap'], true, $cfg['now'], $cfg['deployed']);
}
echo json_encode(['calls'=>$GLOBALS['calls'],'nodes'=>$GLOBALS['nodes'],'out'=>$out]);
"""
PAGE = {"ID": 7, "post_type": "page", "post_name": "factory-dashboard",
        "post_status": "private", "post_content": "[chilly_factory_dashboard]"}

def snap(stages=5, generated="2026-12-21T04:30:00+00:00", status="ok"):
    return {"generated_at": generated, "source_head": "abc1234", "source": "test",
            "source_status": {k: "ok" for k in ("stories","metrics","defects","prs",
            "issues","runs","guardrails","source_head")} | {"prs": status},
            "stages": [{"id": f"s{i}", "name": f"Stage {i}", "rule": "r",
                        "activities": [], "blockers": [], "trace": ["t"]}
                       for i in range(stages)],
            "async": {}, "remediation": {}, "guardrails": {}}

class Story24(unittest.TestCase):
    def run_php(self, mode, page=None, can=True, host="test2.blackbyte.net", **kw):
        php = shutil.which("php") or str(Path.home() / "workspace/tools/bin/php")
        self.assertTrue(Path(php).exists(), "php required, never skip")
        cfg = {"mode": mode, "page": page, "can": can, "host": host, **kw}
        with tempfile.TemporaryDirectory() as td:
            h, j = Path(td) / "h.php", Path(td) / "c.json"
            h.write_text(HARNESS); j.write_text(json.dumps(cfg))
            r = subprocess.run([php, str(h), str(PHP), str(j)],
                               capture_output=True, text=True, timeout=60)
            self.assertEqual(r.returncode, 0, r.stderr + r.stdout)
            return json.loads(r.stdout)

    def writes(self, res):
        return [c for c in res["calls"] if c[0] in ("insert", "update")]

    def test_ensure_creates_private_shortcode_page_on_test2(self):
        res = self.run_php("ensure", page=None, can=True)
        self.assertEqual(self.writes(self.run_php("ensure", page=None, can=False)), [])
        w = self.writes(res); self.assertEqual(len(w), 1, res)
        self.assertEqual(w[0][1]["post_status"], "private")
        self.assertEqual(w[0][1]["post_name"], "factory-dashboard")
        self.assertIn("[chilly_factory_dashboard]", w[0][1]["post_content"])

    def test_ensure_repairs_public_page_preserving_content(self):
        bad = {**PAGE, "post_status": "publish", "post_content": "keep me"}
        w = self.writes(self.run_php("ensure", page=bad))
        self.assertEqual(len(w), 1); self.assertEqual(w[0][0], "update")
        self.assertEqual(w[0][1]["post_status"], "private")
        self.assertIn("keep me", w[0][1]["post_content"])
        self.assertIn("[chilly_factory_dashboard]", w[0][1]["post_content"])

    def test_ensure_noop_when_ready_and_off_host(self):
        self.assertEqual(self.writes(self.run_php("ensure", page=PAGE)), [])
        self.assertEqual(self.writes(self.run_php(
            "ensure", page=None, host="chilly.red")), [])

    def test_admin_bar_link_admin_only_test2_only(self):
        nodes = self.run_php("adminbar", page=PAGE)["nodes"]
        self.assertEqual(len(nodes), 1, nodes)
        self.assertTrue(nodes[0]["href"].endswith("/factory-dashboard/"))
        self.assertIn("Factory Dashboard", nodes[0]["title"])
        self.assertEqual(self.run_php("adminbar", page=PAGE, can=False)["nodes"], [])
        self.assertEqual(self.run_php(
            "adminbar", page=PAGE, host="chilly.red")["nodes"], [])

    def test_marker_proves_page_state_without_pipeline_data(self):
        out = self.run_php("marker", page=PAGE)["out"]
        self.assertIn('data-factory-dashboard-page="ready"', out)
        self.assertIn('data-factory-dashboard-shortcode="1"', out)
        self.assertNotIn("abc1234", out); self.assertNotIn("Stage", out)
        self.assertIn('data-factory-dashboard-page="missing"',
                      self.run_php("marker", page=None)["out"])
        bad = {**PAGE, "post_status": "publish", "post_content": "x"}
        self.assertIn('data-factory-dashboard-page="invalid"',
                      self.run_php("marker", page=bad)["out"])
        self.assertEqual(self.run_php("marker", page=PAGE, host="chilly.red")["out"], "")

    def render(self, s):
        return self.run_php("render", snap=s, now=1797829200, deployed="abc1234")["out"]

    def test_render_fresh_complete_snapshot(self):
        html = self.render(snap())
        self.assertIn('data-stages="5"', html); self.assertIn('data-stale="0"', html)
        self.assertIn('data-source-status="ok"', html)
        self.assertIn('data-generated-at="2026-12-21T04:30:00+00:00"', html)
        self.assertIn("2026-12-21T04:30:00+00:00", html)

    def test_render_incomplete_or_unknown_is_stale_never_pass(self):
        html = self.render(snap(stages=3))
        self.assertIn('data-stages="3"', html); self.assertIn('data-stale="1"', html)
        self.assertIn("unknown", html.lower()); self.assertNotIn("PASS", html)
        html = self.render(snap(status="unknown"))
        self.assertIn('data-source-status="unknown"', html)
        self.assertIn('data-stale="1"', html); self.assertNotIn("PASS", html)
        html = self.render(snap(generated="2026-12-21T09:00:00+00:00"))
        self.assertIn('data-stale="1"', html)
        html = self.render(snap(generated="2026-12-20T00:00:00+00:00"))
        self.assertIn('data-stale="1"', html); self.assertIn("STALE", html)

    def test_missing_source_keys_never_fresh(self):
        # DEF-020: a snapshot missing expected source keys is unknown.
        for missing in ("stories", "metrics", "defects", "issues",
                        "guardrails", "source_head"):
            s = snap(); del s["source_status"][missing]
            html = self.render(s)
            self.assertIn('data-stale="1"', html, missing)
            self.assertIn('data-source-status="unknown"', html, missing)
            self.assertIn(missing, html, missing)
        s = snap(); s["source_status"] = {"prs": "ok", "runs": "ok"}
        self.assertIn('data-stale="1"', self.render(s))

    def test_empty_source_head_and_future_time_never_fresh(self):
        s = snap(); s["source_head"] = ""
        html = self.render(s)
        self.assertIn('data-stale="1"', html); self.assertIn("unknown", html.lower())
        s = snap(); s["source_head"] = "unknown"
        self.assertIn('data-stale="1"', self.render(s))
        # One minute in the future is still future, never fresh.
        html = self.render(snap(generated="2026-12-21T05:01:00+00:00"))
        self.assertIn('data-stale="1"', html); self.assertIn("future", html.lower())

    def test_wrong_type_or_trash_slug_never_ready_or_updated(self):
        # DEF-021: attachment/post/trash/wrong-slug objects with the
        # dashboard slug are not the private dashboard page.
        for bad in ({**PAGE, "post_type": "attachment"},
                    {**PAGE, "post_type": "post"},
                    {**PAGE, "post_status": "trash"},
                    {**PAGE, "post_name": "other-slug"},
                    {k: v for k, v in PAGE.items() if k != "post_type"}):
            out = self.run_php("marker", page=bad)["out"]
            self.assertIn('data-factory-dashboard-page="invalid"', out, bad)
            self.assertNotIn('data-factory-dashboard-page="ready"', out, bad)
            res = self.run_php("ensure", page=bad)
            w = self.writes(res)
            self.assertFalse([c for c in w if c[0] == "update"], (bad, w))
            self.assertEqual(len(w), 1, (bad, w))
            self.assertEqual(w[0][0], "insert")
            self.assertEqual(w[0][1]["post_type"], "page")
            self.assertEqual(w[0][1]["post_status"], "private")
            self.assertEqual(w[0][1]["post_name"], "factory-dashboard")
            lookups = [c for c in res["calls"] if c[0] == "lookup"]
            self.assertTrue(lookups and all(c[2] == "page" for c in lookups), res)

    def test_defects_registered_in_policy(self):
        reg = json.loads((ROOT / "policy/defects.json").read_text())
        by_id = {d["id"]: d for d in reg["defects"]}
        for did in ("DEF-020", "DEF-021"):
            self.assertIn(did, by_id)
            self.assertEqual(by_id[did]["test"],
                             "tests/test_story24_dashboard_admin.py")
            self.assertTrue(by_id[did]["clause"].strip())
            self.assertTrue(by_id[did]["marker"].strip())

    def test_smoke_and_qa_clauses_wired(self):
        smoke = (ROOT / "scripts/staging_smoke.mjs").read_text()
        self.assertIn("data-factory-dashboard-page", smoke)
        self.assertIn("ready", smoke)
        qa = (ROOT / "qa-uiux/run.mjs").read_text()
        self.assertIn("factory-dashboard-page", qa)
        story = (ROOT / "stories/STORY-24-dashboard-admin-link.md").read_text()
        self.assertIn("Sohail 2026-12-21", story)
        self.assertIn("report-only", story)

if __name__ == "__main__":
    unittest.main()
