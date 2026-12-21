"""Story 30: complete fine print before checkout, meta only."""
import pathlib, re, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
FIELDS = ["_chilly_data", "_chilly_validity", "_chilly_speed", "_chilly_fup",
          "_chilly_network", "_chilly_hotspot", "_chilly_activation"]
LABELS = ["Data", "Validity", "Speed", "Fair use", "Network", "Hotspot", "Activation"]

class Story30(unittest.TestCase):
    def setUp(self):
        self.php = (T / "functions.php").read_text()
        self.js = (T / "assets/destination.js").read_text()

    def test_shared_renderer_meta_only(self):
        # One shared renderer; destination inline copy removed (no duplicate).
        self.assertEqual(self.php.count("function chilly_lean_fine_print("), 1)
        body = self.php.split("function chilly_lean_fine_print(")[1].split("\nfunction ")[0]
        for k in FIELDS: self.assertIn(k, body)
        for label in LABELS: self.assertIn(f"'{label}'", body)
        self.assertIn("not provided by supplier", body)
        self.assertIn("get_post_meta", body)
        # Renderer is the only place the field map lives.
        self.assertEqual(self.php.count("'_chilly_activation' =>"), 1)

    def test_all_surfaces_before_checkout(self):
        # Destination rows, home plan cards and product page all use it.
        self.assertGreaterEqual(self.php.count("chilly_lean_fine_print("), 4)
        plans = self.php.split("function chilly_lean_plans(")[1].split("\nfunction ")[0]
        self.assertIn("chilly_lean_fine_print(", plans)
        self.assertIn("woocommerce_single_product_summary", self.php)
        self.assertIn("chilly_lean_product_fine_print", self.php)

    def test_unlimited_daily_limit_clear(self):
        self.assertIn("function chilly_lean_unlimited_note(", self.php)
        body = self.php.split("function chilly_lean_unlimited_note(")[1].split("\nfunction ")[0]
        self.assertIn("chilly_lean_plan_type(", body)   # existing classifier
        self.assertIn("daily allowance", body)
        self.assertIn("fair-use speed", body)
        self.assertIn("not unlimited full-speed", body)
        self.assertIn("daily limit not provided by supplier", body)
        # Note rendered on destination rows and product page via renderer.
        self.assertIn("chilly_lean_unlimited_note(", self.php.split(
            "function chilly_lean_fine_print(")[1].split("\nfunction ")[0])

    def test_cart_checkout_carry_fine_print(self):
        self.assertIn("data-fine-print", self.php)       # row carries it
        self.assertIn("finePrint", self.js)              # stored in cart item
        self.assertIn("chilly-cart-fine", self.js)       # shown cart+checkout
        self.assertIn("not saved with this cart item", self.js)  # legacy honest
        qa = (R / "qa-uiux/run.mjs").read_text()
        self.assertIn("fine-print-before-checkout", qa)

    def test_no_popular_no_purchase_path(self):
        for src in (self.php, self.js):
            self.assertNotRegex(src, re.compile(r"most.popular", re.I))
        self.assertNotIn("add-to-cart=", self.js)
        self.assertIn("Checkout (dry-run)", self.php)

if __name__ == "__main__":
    unittest.main()
