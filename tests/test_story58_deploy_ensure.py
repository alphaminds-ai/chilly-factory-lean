import json, os, shutil, subprocess, tempfile, time, unittest
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
PHP = ROOT / "wp-content/plugins/example-hello-v2/src/FactoryDashboard.php"
TOKEN = "a" * 64
HARNESS = r"""<?php
define('ABSPATH', '/tmp/'); define('OBJECT', 'OBJECT');
$cfg = json_decode(file_get_contents($argv[2]), true);
$_SERVER['HTTP_HOST'] = $cfg['host'];
$_SERVER['REQUEST_METHOD'] = $cfg['method'];
$GLOBALS['calls'] = []; $GLOBALS['occupants'] = []; $GLOBALS['store'] = [];
foreach ($cfg['occupants'] as $o) { $o = (object) $o;
    $GLOBALS['occupants'][] = $o; $GLOBALS['store'][$o->ID] = $o; }
function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_attr($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_url($s){return (string)$s;}
function wp_login_url(){return '/wp-login.php';}
function home_url($p='/'){return 'https://test2.blackbyte.net'.$p;}
function current_user_can($c){return false;} // anonymous deploy caller
function plugins_url($p,$f){return '/plugins/'.$p;}
function wp_enqueue_style(...$a){} function wp_enqueue_script(...$a){}
function add_shortcode($n,$f){}
function add_action(...$a){$GLOBALS['calls'][]=['action',$a[0],$a[1] ?? '',$a[2] ?? ''];}
function get_page_by_path($s,$o=null,$t=null){
    foreach ($GLOBALS['occupants'] as $occ) {
        if ('page' === $occ->post_type && $s === $occ->post_name) { return $occ; } }
    return null; }
function get_post_stati(){return array_fill_keys(['publish','private','draft',
    'pending','future','trash','inherit','auto-draft'],'x');}
function get_posts($args){ $out = [];
    foreach ($GLOBALS['occupants'] as $occ) {
        if (in_array($occ->post_type,(array)$args['post_type'],true)
            && $args['name'] === $occ->post_name
            && in_array($occ->post_status,(array)$args['post_status'],true)) {
            $out[] = $occ; } }
    return $out; }
function wp_insert_post($a){ $GLOBALS['calls'][] = ['insert',$a];
    $obj = (object)['ID'=>99,'post_type'=>$a['post_type'],
        'post_status'=>$a['post_status'],'post_name'=>$a['post_name'],
        'post_title'=>$a['post_title'],'post_content'=>$a['post_content']];
    $GLOBALS['occupants'][] = $obj; $GLOBALS['store'][99] = $obj; return 99; }
function get_post($id){ return $GLOBALS['store'][$id] ?? null; }
function wp_delete_post($id,$f=false){ $GLOBALS['calls'][] = ['delete',$id]; }
function wp_update_post($a){ $GLOBALS['calls'][] = ['update',$a];
    foreach (['post_status','post_content'] as $k) {
        if (isset($a[$k])) { $GLOBALS['store'][$a['ID']]->$k = $a[$k]; } }
    return $a['ID']; }
class WP_Admin_Bar { public function add_node($n){} }
require dirname($argv[1]) . '/PublicCache.php';
require $argv[1];
$results = [];
for ($i = 0; $i < $cfg['repeat']; $i++) {
    $results[] = chilly_factory_dashboard_deploy_ensure(
        $cfg['presented'], $cfg['token_file'], $cfg['now'],
        $cfg['htaccess'], $cfg['backup']); }
echo json_encode(['calls'=>$GLOBALS['calls'],'results'=>$results,
    'store'=>array_map(fn($o)=>(array)$o,array_values($GLOBALS['store']))]);
"""
PAGE = {"ID": 7, "post_type": "page", "post_name": "factory-dashboard",
        "post_status": "private", "post_content": "[chilly_factory_dashboard]"}
class Story58(unittest.TestCase):
    def run_php(self, presented=TOKEN, token_file_content=TOKEN, age=0,
                host="test2.blackbyte.net", method="POST", occupants=(),
                repeat=1):
        php = shutil.which("php") or str(Path.home() / "workspace/tools/bin/php")
        self.assertTrue(Path(php).exists(), "php required, never skip")
        now = int(time.time())
        with tempfile.TemporaryDirectory() as td:
            tf = Path(td) / "deploy-ensure-token.txt"
            if token_file_content is not None:
                tf.write_text(token_file_content + "\n")
                os.utime(tf, (now - age, now - age))
            ht = Path(td) / ".htaccess"
            ht.write_text("# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n")
            cfg = {"host": host, "method": method, "presented": presented,
                   "token_file": str(tf), "now": now,
                   "htaccess": str(ht), "backup": str(Path(td) / "backup.txt"),
                   "occupants": list(occupants), "repeat": repeat}
            h, j = Path(td) / "h.php", Path(td) / "c.json"
            h.write_text(HARNESS); j.write_text(json.dumps(cfg))
            r = subprocess.run([php, str(h), str(PHP), str(j)],
                               capture_output=True, text=True, timeout=60)
            self.assertEqual(r.returncode, 0, r.stderr + r.stdout)
            res = json.loads(r.stdout); res["token_exists"] = tf.exists()
            return res
    def writes(self, res):
        return [c for c in res["calls"] if c[0] in ("insert", "update")]

    def test_correct_token_creates_private_page_and_consumes(self):
        res = self.run_php()
        self.assertEqual(res["results"], [{"status": 200, "state": "ready"}])
        self.assertFalse(res["token_exists"], "token must be deleted after use")
        w = self.writes(res); self.assertEqual(len(w), 1)
        self.assertEqual(w[0][1]["post_status"], "private")
        self.assertIn("[chilly_factory_dashboard]", w[0][1]["post_content"])
    def test_replay_is_denied_no_second_write(self):
        res = self.run_php(repeat=2)
        self.assertEqual(res["results"][1], {"status": 403, "state": "denied"})
        self.assertEqual(len(self.writes(res)), 1)
    def test_wrong_absent_malformed_no_write_no_delete(self):
        for kw in ({"presented": "b" * 64}, {"presented": "short"},
                   {"presented": None}, {"token_file_content": None},
                   {"token_file_content": "not-a-token"}):
            res = self.run_php(**kw)
            self.assertEqual(self.writes(res), [], kw)
            if kw.get("token_file_content", TOKEN) is not None:
                self.assertTrue(res["token_exists"], kw)
            if kw.get("presented", TOKEN) is None:  # absent header untouched
                self.assertEqual(res["results"], [None], kw)
            else:
                self.assertEqual(res["results"][0]["status"], 403, kw)
    def test_expired_consumed_nothing_ensured(self):
        res = self.run_php(age=901)
        self.assertEqual(res["results"], [{"status": 410, "state": "expired"}])
        self.assertEqual(self.writes(res), []); self.assertFalse(res["token_exists"])
    def test_off_host_and_non_post_no_write_token_kept(self):
        for kw in ({"host": "chilly.red"}, {"method": "GET"}):
            res = self.run_php(**kw)
            self.assertEqual(res["results"][0]["status"], 403, kw)
            self.assertEqual(self.writes(res), [], kw)
            self.assertTrue(res["token_exists"], kw)
    def test_occupant_blocks_insert_token_consumed_409(self):
        occ = {**PAGE, "ID": 8, "post_type": "attachment",
               "post_status": "trash", "post_content": ""}
        res = self.run_php(occupants=[occ])
        self.assertEqual(res["results"], [{"status": 409, "state": "invalid"}])
        self.assertEqual(self.writes(res), []); self.assertFalse(res["token_exists"])
    def test_repairs_public_page_preserving_content(self):
        bad = {**PAGE, "post_status": "publish", "post_content": "keep me"}
        res = self.run_php(occupants=[bad])
        self.assertEqual(res["results"], [{"status": 200, "state": "ready"}])
        self.assertIn("keep me", res["store"][0]["post_content"])
        self.assertEqual(res["store"][0]["post_status"], "private")
    def test_workflow_and_smoke_static_contract(self):
        wf = (ROOT / ".github/workflows/staging-deploy.yml").read_text()
        smoke = (ROOT / "scripts/staging_smoke.mjs").read_text()
        php = PHP.read_text()
        self.assertIn("secrets.token_hex(32)", wf)
        self.assertIn("X-Chilly-Deploy-Ensure", wf); self.assertIn("hash_equals", php)
        self.assertIn("deploy-ensure-token.txt", wf)
        self.assertIn("deploy-ensure-token.txt", smoke)  # not web-readable
        self.assertNotIn("X-Chilly-Deploy-Ensure", smoke)  # smoke anonymous
        for line in wf.splitlines():
            if "print" in line or "echo" in line:
                self.assertNotIn("token", line.lower(), line)
        self.assertNotIn("GITHUB_OUTPUT", wf.split("token_hex")[1].split("smoke:")[0])
        self.assertLess(wf.index("FTPS upload"), wf.index("token_hex"),
                        "token uploaded only after new code")
        self.assertLess(php.index("unlink"), php.index("chilly_factory_dashboard_page( true )"),
                        "consume before ensure")
if __name__ == "__main__":
    unittest.main()
