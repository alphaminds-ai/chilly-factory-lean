"""Story 55 / DEF-019: unlimited toggle showed (0) on 214 of 226
destinations because only the plan name was checked. Unlimited now
means name says Unlimited OR one-day validity with fair-use meta
(daily allowance, then throttled continuation). Fixed is the rest.
Facts derive only from published title/meta; nothing invented."""
import json, pathlib, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
class Story55(unittest.TestCase):
    def test_classification_behaviour(self):
        php = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")
        code = r'''
define("ABSPATH", "/tmp/");
function add_action(...$a) {}
function add_shortcode(...$a) {}
function add_filter(...$a) {}
require "wp-content/themes/chilly-lean/functions.php";
$cases = [
  // name-unlimited multi-day stays unlimited
  ["Japan Unlimited 10GB", "7 days validity", "", "unlimited"],
  // daily allowance + fair-use continuation is unlimited
  ["UAE 1GB 1Day", "1 day validity", "Fair use: 512kbps after daily allowance", "unlimited"],
  // daily with no fair-use meta stays fixed (Turkey 500MB 1Day)
  ["Turkey 500MB 1Day", "1 day validity", "", "fixed"],
  ["Turkey 500MB 1Day", "1 day validity", "  ", "fixed"],
  ["Turkey 500MB 1Day", "1 day validity", null, "fixed"],
  // fixed multi-day stays fixed even with fair-use meta
  ["India 3GB", "30 days validity", "Fair use: 512kbps", "fixed"],
  ["India 3GB", "", "", "fixed"],
];
$counts = ["all" => 0, "unlimited" => 0, "fixed" => 0];
foreach ($cases as [$title, $validity, $fup, $want]) {
  $got = chilly_lean_plan_type($title, $validity, $fup);
  assert($got === $want, "$title => $got, want $want");
  $counts["all"]++; $counts[$got]++;
}
assert($counts === ["all" => 7, "unlimited" => 2, "fixed" => 5]);
echo "classification OK";
'''
        out = subprocess.run([php, "-d", "zend.assertions=1", "-d",
                              "assert.exception=1", "-r", code],
                             cwd=R, capture_output=True, text=True)
        self.assertEqual(out.returncode, 0, out.stderr + out.stdout)
        self.assertIn("classification OK", out.stdout)
    def test_single_classification_counts_rows_note(self):
        php = (T / "functions.php").read_text()
        # One classification function; destination counts/rows read one
        # result, and Story 30's daily-limit note reuses the same
        # classifier (definition + destination + note = 3 mentions).
        self.assertEqual(php.count("chilly_lean_plan_type("), 3)
        self.assertEqual(php.count("function chilly_lean_plan_type("), 1)
        self.assertIn("$counts[ $plan_types[ $i ] ]++", php)
        self.assertIn("data-plan-type=\"' . esc_attr( $plan_types[ $i ] )", php)
        self.assertIn("_chilly_fup", php)
        self.assertIn("chilly-unlimited-note", php)
        self.assertIn("Unlimited includes daily plans that continue at the "
                      "fair-use speed shown on each plan after the daily allowance", php)
    def test_qa_and_policy_markers(self):
        qa = (R / "qa-uiux/run.mjs").read_text()
        for m in ["data-type-toggle-unlimited-live",
                  "data-type-toggle-daily-fup-live"]:
            self.assertIn(m, qa)
        self.assertIn("United Arab Emirates", qa)
        reg = json.loads((R / "policy/defects.json").read_text())
        d = [x for x in reg["defects"] if x["id"] == "DEF-019"]
        self.assertEqual(len(d), 1)
        self.assertEqual(d[0]["test"], "tests/test_story55_unlimited_toggle.py")
        self.assertIn("data-type-toggle-daily-fup-live", d[0]["marker"])
if __name__ == "__main__": unittest.main()
