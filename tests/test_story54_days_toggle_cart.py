"""Story 54: days selector for one-day plans, Unlimited/Fixed toggle,
clear dry-run cart/checkout. Facts derive live from published products."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
class Story54(unittest.TestCase):
    def test_days_selector_one_day_only_clear_total(self):
        php = (T/"functions.php").read_text(); js = (T/"assets/destination.js").read_text()
        self.assertIn("chilly-days-selector", php)
        self.assertIn("data-one-day", php)          # eligibility from validity meta
        self.assertIn("_chilly_validity", php)
        self.assertIn("chilly-days-minus", php); self.assertIn("chilly-days-plus", php)
        self.assertIn("chilly-price-breakdown", php)
        self.assertIn("Math.min(30", js); self.assertIn("Math.max(1", js)  # clamp 1-30
        self.assertIn("unit * d", js)            # total maths
    def test_unlimited_fixed_toggle_live_counts(self):
        php = (T/"functions.php").read_text(); js = (T/"assets/destination.js").read_text()
        self.assertIn("chilly-data-toggle", php)
        self.assertIn("data-plan-type", php)
        self.assertIn("Unlimited data", php); self.assertIn("Fixed data", php)
        self.assertIn("stripos", php)               # type from published plan name
        self.assertIn("data-filter", js)
        self.assertIn("chilly-no-matching-plans", php)
    def test_cart_checkout_dryrun_clear(self):
        php = (T/"functions.php").read_text(); js = (T/"assets/destination.js").read_text()
        h = (T/"parts/header.html").read_text()
        self.assertIn("chilly-add-to-cart", php)
        self.assertIn("chilly-cart-link", h)
        self.assertIn("chilly-dryrun-cart", php); self.assertIn("chilly-dryrun-checkout", php)
        self.assertIn("Pay (dry-run disabled)", php)
        self.assertIn("no payment is taken", php)
        self.assertIn("chilly-dryrun-cart", js)     # browser-only dry-run cart
        self.assertNotIn("add-to-cart=", js)        # no Woo order path
    def test_qa_and_policy_markers(self):
        qa = (R/"qa-uiux/run.mjs").read_text()
        for m in ["days-selector-total","data-type-toggle","add-to-cart-dryrun",
                  "cart-clear-total","checkout-dryrun-summary"]:
            self.assertIn(m, qa)
        reg = json.loads((R/"policy/defects.json").read_text())
        ids = {d["id"] for d in reg["defects"]}
        self.assertTrue({"DEF-016","DEF-017","DEF-018"} <= ids)
if __name__ == "__main__": unittest.main()
