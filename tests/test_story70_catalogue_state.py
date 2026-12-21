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
CONTRACT = (ROOT / "stories/STORY-70-catalogue-state.md").read_text()
DEFECTS = json.loads((ROOT / "policy/defects.json").read_text())


class TestStory70(unittest.TestCase):
    def test_derive_state_transitions(self):
        # Behaviour, not source shape: every state transition of the
        # pure derivation, including the exact smoke evidence.
        php = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")
        code = r'''
require "wp-content/plugins/example-hello-v2/src/EsimAccessCatalogue.php";
use ChillyLean\EsimAccessCatalogue;
$cases = [
  // stored, finished, published, total, destinations, categories, lock, want state, want reason
  ["complete", true, 3288, 3288, 226, 226, false, "complete", "ok"],
  ["complete", true, 3000, 3000, 200, 210, false, "complete", "ok"],
  ["importing", false, 3287, 3288, 226, 226, false, "incomplete", "published-below-total"],
  ["importing", false, 3287, 3288, 0, 226, true, "importing", "importing"],
  ["importing", false, 3288, 3288, 226, 226, false, "incomplete", "import-not-finished"],
  ["complete", false, 3288, 3288, 226, 226, false, "incomplete", "import-not-finished"],
  ["complete", true, 3287, 3288, 226, 226, false, "incomplete", "published-below-total"],
  ["complete", true, 3289, 3288, 226, 226, false, "incomplete", "published-exceeds-total"],
  ["complete", true, 3288, 3288, 0, 226, false, "incomplete", "destinations-missing"],
  ["complete", true, 3288, 3288, 226, 225, false, "incomplete", "categories-below-destinations"],
  ["failed", false, 3287, 3288, 226, 226, false, "failed", "import-failed"],
  ["incomplete", false, 3287, 3288, 226, 226, false, "incomplete", "published-below-total"],
  ["unknown", false, 0, 0, 0, 0, false, "unknown", "missing-total"],
  ["pending", false, 10, 10, 5, 5, false, "unknown", "missing-total"],
];
foreach ($cases as $i => $c) {
  if ("pending" === $c[0]) { $c[3] = 0; }
  $r = EsimAccessCatalogue::deriveState($c[0], $c[1], $c[2], $c[3], $c[4], $c[5], $c[6]);
  assert($r["state"] === $c[7] && $r["reason"] === $c[8], "case $i: " . json_encode($r));
  assert($r["finished"] === ("complete" === $c[7]), "case $i finished");
}
echo "derive OK";
'''
        out = subprocess.run(
            [php, "-d", "zend.assertions=1", "-d", "assert.exception=1", "-r", code],
            cwd=ROOT, capture_output=True, text=True)
        self.assertEqual(out.returncode, 0, out.stderr)
        self.assertIn("derive OK", out.stdout)
        self.assertIn("case Incomplete = 'incomplete'", ENGINE)

    def test_marker_derives_live_never_stored_destinations(self):
        marker = PLUGIN.split("function chilly_catalogue_marker")[1].split("add_action")[0]
        self.assertIn("chilly_catalogue_derived()", marker)
        self.assertIn("data-reason", marker)
        self.assertIn("data-finished", marker)
        # The defect: destinations read from the stored option.
        self.assertNotIn("$p['destinations']", PLUGIN)
        self.assertNotIn("['stored']['destinations']", marker)
        counts = PLUGIN.split("function chilly_catalogue_live_counts")[1].split("\n}\n")[0]
        # Destinations: supplier categories with a published product.
        for token in ("_chilly_location_code", "term_relationships",
                      "post_status = %s", "'publish'", "_chilly_supplier"):
            self.assertIn(token, counts)

    def test_reconcile_stale_importing_idempotent(self):
        rec = PLUGIN.split("function chilly_catalogue_reconcile")[1].split("add_action")[0]
        self.assertIn("chilly_catalogue_host_ok()", rec)  # test2 only
        # Story 71: decision moved to pure reconcileAction (promote/demote/none).
        self.assertIn("reconcileAction(", rec)
        self.assertIn("'promote-complete'", rec)
        self.assertIn("'incomplete'", rec)
        self.assertIn("$d['reason']", rec)
        # Only a stale lock is cleared (compare-and-delete of the
        # exact value read); active import untouched, unauthenticated
        # visitors never write (Story 71 repair).
        self.assertIn("if ( $d['lock_active'] )", rec)
        self.assertIn("chilly_catalogue_delete_option_if(", rec)
        self.assertIn("wp_doing_cron()", rec)
        self.assertIn("add_action( 'init', 'chilly_catalogue_reconcile', 49 )", PLUGIN)
        # Scheduler runs after reconcile and retries bounded.
        self.assertIn("add_action( 'init', 'chilly_schedule_catalogue_sync', 50 )", PLUGIN)
        self.assertIn("time() - $attempted_at < 60", PLUGIN)

    def test_bulk_resync_heartbeat_and_finished_write(self):
        for token in ("chilly_catalogue_existing_map", "_chilly_catalogue_hash",
                      "_chilly_provisioning_dry_run", "_catalog_visibility",
                      "hash_equals( $pkg_hash", "time() - $last_beat >= 30",
                      "chilly_catalogue_heartbeat( $last_beat )",
                      "EsimAccessCatalogue::lockActive( (int) $lock_raw, time() )",
                      "'finished'     => $complete ? 1 : 0",
                      "$live['published'] === $total",
                      "'destinations' => $live['destinations']"):
            self.assertIn(token, PLUGIN)
        self.assertNotIn("time() - $lock_at < 900", PLUGIN)
        # Stored complete alone never skips the repairing re-sync.
        self.assertGreaterEqual(
            PLUGIN.count("'complete' === chilly_catalogue_derived()['state']"), 2)

    def test_smoke_qa_stricter_not_weaker(self):
        for src in (SMOKE, QA):
            self.assertIn('state !== "complete"' if src is SMOKE else 'state === "complete"', src)
            self.assertIn('finished !== "1"' if src is SMOKE else 'finished === "1"', src)
            self.assertIn('reason !== "ok"' if src is SMOKE else 'reason === "ok"', src)
            self.assertIn("published) !== Number(catalogue.total)" if src is SMOKE
                          else "published) === Number(c.total)", src)
            self.assertNotIn("3288", src)  # no exact count hardcoded
            self.assertNotIn("3287", src)
        self.assertIn("catalogue poll state=", SMOKE)
        self.assertIn("reason=${catalogue?.reason}", SMOKE)

    def test_contract_acdsp_and_def030(self):
        for token in ("## Ask Check Decide Save Pick", "Story ask:", "- ASK:",
                      "- CHECK:", "- DECIDE:", "- SAVE:", "- PICK:",
                      "policy/gates.json", "Story 70", "DEF-030",
                      "50864729385", "50866185597", "3287", "3288"):
            self.assertIn(token, CONTRACT)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(len(ids), len(set(ids)))
        self.assertIn("DEF-030", ids)
        self.assertEqual(ids, sorted(ids))  # append order preserved
        i30 = ids.index("DEF-030")
        self.assertGreaterEqual(i30, 2)
        # DEF-030 keeps its neighbours/order; later defects may follow it.
        self.assertEqual(ids[i30 - 2:i30 + 2],
                         ["DEF-028", "DEF-029", "DEF-030", "DEF-031"])
        d30 = [d for d in DEFECTS["defects"] if d["id"] == "DEF-030"]
        self.assertEqual([d["test"] for d in d30],
                         ["tests/test_story70_catalogue_state.py"])


if __name__ == "__main__":
    unittest.main()
