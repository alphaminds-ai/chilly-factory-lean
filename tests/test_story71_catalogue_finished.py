import json
import pathlib
import shutil
import subprocess
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
PLUGIN = (ROOT / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
ENGINE = (ROOT / "wp-content/plugins/example-hello-v2/src/EsimAccessCatalogue.php").read_text()
SMOKE = (ROOT / "scripts/staging_smoke.mjs").read_text()
QA = (ROOT / "qa-uiux/run.mjs").read_text()
CONTRACT = (ROOT / "stories/STORY-71-catalogue-finished.md").read_text()
DEFECTS = json.loads((ROOT / "policy/defects.json").read_text())


def php_out(code):
    php = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")
    out = subprocess.run(
        [php, "-d", "zend.assertions=1", "-d", "assert.exception=1", "-r", code],
        cwd=ROOT, capture_output=True, text=True)
    assert out.returncode == 0, out.stderr
    return out.stdout


class TestStory71(unittest.TestCase):
    def test_lock_active_stale_vs_recent(self):
        # Behaviour: heartbeat age decides active vs stale/absent.
        out = php_out(r'''
require "wp-content/plugins/example-hello-v2/src/EsimAccessCatalogue.php";
use ChillyLean\EsimAccessCatalogue;
$now = 1000000;
$cases = [
  [0, false],           // absent lock: no live writer
  [$now, true],         // just beaten
  [$now - 30, true],    // heartbeat cadence
  [$now - 179, true],   // last active second
  [$now - 180, false],  // stale boundary
  [$now - 3600, false], // long dead writer
  [$now + 3600, false], // future-dated: skew/corrupt, never active forever
];
foreach ($cases as $i => $c) {
  assert(EsimAccessCatalogue::lockActive($c[0], $now) === $c[1], "lock case $i");
}
echo "lock OK";
''')
        self.assertIn("lock OK", out)
        self.assertIn("EsimAccessCatalogue::lockActive( $lock_at, time() )", PLUGIN)
        self.assertIn("data-lock-active", PLUGIN)
        self.assertIn("data-lock-age", PLUGIN)

    def test_reconcile_promotes_stale_counts_complete_idempotent(self):
        # Exact smoke 50870083685 shape: importing, finished 0,
        # counts complete, no live writer -> promote; repeat -> none.
        out = php_out(r'''
require "wp-content/plugins/example-hello-v2/src/EsimAccessCatalogue.php";
use ChillyLean\EsimAccessCatalogue;
$a = EsimAccessCatalogue::reconcileAction("importing", false, 3288, 3288, 226, 226, false, true);
assert($a === "promote-complete", $a);
// After promotion the record is complete+finished: idempotent none.
$b = EsimAccessCatalogue::reconcileAction("complete", true, 3288, 3288, 226, 226, false, true);
assert($b === "none", $b);
// Demoted incomplete with counts later complete also promotes.
$c = EsimAccessCatalogue::reconcileAction("incomplete", false, 3000, 3000, 200, 210, false, true);
assert($c === "promote-complete", $c);
// Stored complete but finished flag lost promotes back truthfully.
$d = EsimAccessCatalogue::reconcileAction("complete", false, 3288, 3288, 226, 226, false, true);
assert($d === "promote-complete", $d);
echo "promote OK";
''')
        self.assertIn("promote OK", out)
        rec = PLUGIN.split("function chilly_catalogue_reconcile")[1].split("add_action")[0]
        for token in ("chilly_catalogue_host_ok()", "reconcileAction(",
                      "'promote-complete'", "$stored['finished'] = 1",
                      "$stored['state'] = 'complete'", "hash_equals( $snap_hash",
                      "chilly_catalogue_derived( true )",
                      "! $d['lock_active']"):
            self.assertIn(token, rec)
        self.assertIn("add_action( 'init', 'chilly_catalogue_reconcile', 49 )", PLUGIN)

    def test_active_import_never_promoted_smoke_waits_bounded(self):
        # Recent heartbeat: no promote/demote, honest importing even
        # with counts already complete; smoke/QA wait bounded.
        out = php_out(r'''
require "wp-content/plugins/example-hello-v2/src/EsimAccessCatalogue.php";
use ChillyLean\EsimAccessCatalogue;
$a = EsimAccessCatalogue::reconcileAction("importing", false, 3288, 3288, 226, 226, true, true);
assert($a === "none", $a);
$r = EsimAccessCatalogue::deriveState("importing", false, 3288, 3288, 226, 226, true);
assert($r["state"] === "importing" && $r["reason"] === "importing" && $r["finished"] === false, json_encode($r));
echo "active OK";
''')
        self.assertIn("active OK", out)
        rec = PLUGIN.split("function chilly_catalogue_reconcile")[1].split("add_action")[0]
        self.assertIn("if ( $d['lock_active'] )", rec)
        # Bounded waits inside existing deadlines; assertions unweakened.
        self.assertIn("CATALOGUE_WAIT_MS = 300_000", SMOKE)
        self.assertIn("SMOKE_DEADLINE_MS = 7 * 60_000", SMOKE)
        self.assertIn("catalogueWaited", SMOKE)
        self.assertIn("finished=${catalogue?.finished}", SMOKE)
        self.assertIn("lockAge=${catalogue?.lockAge}", SMOKE)
        self.assertIn('finished !== "1"', SMOKE)
        self.assertIn('reason !== "ok"', SMOKE)
        self.assertIn("CATALOGUE_WAIT_MS = 240_000", QA)
        self.assertIn("catalogueWaited", QA)
        self.assertIn("QA catalogue poll", QA)
        self.assertIn('finished === "1"', QA)
        self.assertIn('reason === "ok"', QA)
        for src in (SMOKE, QA):
            self.assertNotIn("3288", src)  # no exact count hardcoded

    def test_no_promote_without_provenance_or_counts(self):
        out = php_out(r'''
require "wp-content/plugins/example-hello-v2/src/EsimAccessCatalogue.php";
use ChillyLean\EsimAccessCatalogue;
$cases = [
  // stored, finished, published, total, dest, cat, lock, provenance, want
  ["importing", false, 3288, 3288, 226, 226, false, false, "demote-incomplete"], // hash/Woo mismatch
  ["importing", false, 3287, 3288, 226, 226, false, true, "demote-incomplete"],  // below total
  ["importing", false, 3289, 3288, 226, 226, false, true, "demote-incomplete"],  // exceeds total
  ["importing", false, 3288, 3288, 0, 226, false, true, "demote-incomplete"],    // no destinations
  ["importing", false, 3288, 3288, 226, 225, false, true, "demote-incomplete"],  // categories short
  ["complete", true, 3287, 3288, 226, 226, false, true, "demote-incomplete"],    // complete but counts broke
  ["failed", false, 3288, 3288, 226, 226, false, true, "none"],                  // failed never promotes
  ["unknown", false, 3288, 3288, 226, 226, false, true, "none"],
  ["pending", false, 3288, 3288, 226, 226, false, true, "none"],
  ["incomplete", false, 3287, 3288, 226, 226, false, true, "none"],              // already honest, scheduler retries
];
foreach ($cases as $i => $c) {
  $a = EsimAccessCatalogue::reconcileAction($c[0], $c[1], $c[2], $c[3], $c[4], $c[5], $c[6], $c[7]);
  assert($a === $c[8], "case $i: $a want {$c[8]}");
}
echo "guard OK";
''')
        self.assertIn("guard OK", out)
        self.assertIn("function countsComplete", ENGINE)
        self.assertIn("function reconcileAction", ENGINE)

    def test_contract_acdsp_and_def031(self):
        for token in ("## Ask Check Decide Save Pick", "Story ask:", "- ASK:",
                      "- CHECK:", "- DECIDE:", "- SAVE:", "- PICK:",
                      "policy/gates.json", "Story 71", "DEF-031",
                      "50870083685", "3a80fe3", "3288", "226"):
            self.assertIn(token, CONTRACT)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(len(ids), len(set(ids)))
        self.assertEqual(ids[-1], "DEF-031")
        d31 = [d for d in DEFECTS["defects"] if d["id"] == "DEF-031"]
        self.assertEqual([d["test"] for d in d31],
                         ["tests/test_story71_catalogue_finished.py"])


if __name__ == "__main__":
    unittest.main()
