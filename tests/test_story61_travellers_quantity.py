"""Story 61: travellers 1-10, total = unit x days x travellers.
DEF-024: cart maths must not print x 1 day for fixed plans."""
import json, pathlib, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
F, JS = (T / "functions.php").read_text(), (T / "assets/destination.js").read_text()
CSS, QA = (T / "style.css").read_text(), (R / "qa-uiux/run.mjs").read_text()
class Story61(unittest.TestCase):
    def test_clamp_and_total_math(self):
        node = shutil.which("node")
        self.assertIsNotNone(node, "node required, unknown is not PASS")
        code = r'''
const fs = require("fs"), vm = require("vm"), store = {};
const sandbox = { console, Event: class {},
  localStorage: { getItem: k => store[k] ?? null, setItem: (k, v) => { store[k] = v; } },
  document: { querySelector: () => null, querySelectorAll: () => [] } };
sandbox.window = sandbox;
vm.runInNewContext(fs.readFileSync(
  "wp-content/themes/chilly-lean/assets/destination.js", "utf8"), sandbox);
const m = sandbox.window.chillyCartMath;
const eq = (got, want, label) => { if (got !== want)
  throw new Error(label + ": " + got + " != " + want); };
eq(m.clampTravellers(undefined), 1, "legacy"); eq(m.clampTravellers(""), 1, "empty");
eq(m.clampTravellers("abc"), 1, "unreadable");
eq(m.clampTravellers(0), 1, "zero"); eq(m.clampTravellers(-4), 1, "negative");
eq(m.clampTravellers(3.9), 3, "fractional"); eq(m.clampTravellers(10), 10, "top");
eq(m.clampTravellers(99), 10, "over range clamps");
eq(m.lineTotal(2.5, 3, 4), 30, "one-day total");
eq(m.lineTotal(9.99, 1, 3), 29.97, "fixed total, days multiplier 1");
eq(m.lineTotal(2.5, 3, 99), 75, "stored over-range clamped");
eq(m.lineTotal(2.5, 3, undefined), 7.5, "legacy defaults to 1");
const items = [{unitUsd: 2.5, days: 3, travellers: 4},
               {unitUsd: 9.99, days: 1, travellers: 3}, {unitUsd: 5, days: 2}];
eq(items.reduce((s, i) => s + m.lineTotal(i.unitUsd, i.days, i.travellers), 0),
   69.97, "grand total with legacy item");
console.log("travellers math OK");'''
        out = subprocess.run([node, "-e", code], cwd=R, capture_output=True, text=True)
        self.assertEqual(out.returncode, 0, out.stderr + out.stdout)
        self.assertIn("travellers math OK", out.stdout)
    def test_selector_markup_and_targets(self):
        for m in ["chilly-travellers-selector", "chilly-travellers-minus",
                  "chilly-travellers-plus", "chilly-travellers-input", "Travellers",
                  "Remove one traveller", "Add one traveller",
                  "Number of travellers", 'min="1" max="10" step="1" value="1"']:
            self.assertIn(m, F)
        # Shares the 44px days-stepper styles; no duplicated UI.
        self.assertIn(".chilly-days-minus,.chilly-days-plus,.chilly-travellers-minus,"
                      ".chilly-travellers-plus{width:44px;height:44px", CSS)
        self.assertIn(".chilly-days-input,.chilly-travellers-input{width:64px;min-height:44px", CSS)
        self.assertIn(".chilly-cart-qty-btn", CSS)
    def test_cart_checkout_wiring(self):
        for m in ["travellers: travellers()", "oneDay: oneDay",
                  "chilly-cart-qty-btn chilly-cart-qty-",
                  "Remove one traveller from", "Add one traveller to",
                  "lineTotal(item.unitUsd, item.days, item.travellers)",
                  '" traveller"', '" travellers"']:
            self.assertIn(m, JS)
        self.assertIn("Pay (dry-run disabled)", F)  # dry-run stays
        self.assertNotIn("fetch(", JS)
        for m in ["travellers-quantity", "travellers-legacy-cart"]:
            self.assertIn(m, QA)
    def test_legacy_and_fixed_honesty(self):
        self.assertIn("i.travellers = clampTravellers(i.travellers)", JS)
        self.assertIn("item.oneDay === false", JS)  # fixed: no day claim
        reg = json.loads((R / "policy/defects.json").read_text())
        d = [x for x in reg["defects"] if x["id"] == "DEF-024"]
        self.assertEqual(len(d), 1)
        self.assertEqual(d[0]["test"], "tests/test_story61_travellers_quantity.py")
        self.assertIn("travellers-quantity", d[0]["marker"])
if __name__ == "__main__":
    unittest.main()
