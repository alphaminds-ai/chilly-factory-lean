"""Story 86: checkout terms tick-box and refund request (DEF-047)."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
THEME = (R / "wp-content/themes/chilly-lean/functions.php").read_text()
JS = (R / "wp-content/themes/chilly-lean/assets/destination.js").read_text()
PLUGIN = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-86-terms-refund.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())

class Story86(unittest.TestCase):
    def test_terms_tick_box(self):
        self.assertIn('name="chilly_terms_accept" value="1" required', THEME)
        self.assertIn("data-terms-consent", THEME)
        self.assertIn("home_url( '/terms/' )", THEME)
        self.assertIn("home_url( '/refund-policy/' )", THEME)
        self.assertNotIn('chilly_terms_accept" value="1" checked', THEME)
    def test_ticking_never_enables_payment(self):
        self.assertIn('class="chilly-pay-btn" disabled', THEME)
        self.assertIn("Payment stays disabled on this dry-run staging site", JS)
        self.assertNotIn("pay.disabled = false", JS)
        self.assertNotIn(".disabled=false", JS)
    def test_refund_request_form(self):
        self.assertIn("data-refund-request", PLUGIN)
        self.assertIn('name="refund_order_ref"', PLUGIN)
        self.assertIn('name="refund_reason"', PLUGIN)
        self.assertIn("'refund' === $source ? 'refund' : 'general'", PLUGIN)
        self.assertIn("chilly_support_rate_count", PLUGIN)
    def test_refund_honesty_and_validation(self):
        self.assertIn("does not approve or pay a refund", PLUGIN)
        self.assertIn("Plan could not be provisioned", PLUGIN)
        self.assertIn("'/^[A-Za-z0-9-]{0,40}$/'", PLUGIN)
        self.assertIn("$refund_valid", PLUGIN)
        self.assertIn('rec("terms-refund-86"', QA)
        self.assertIn("DEF-047", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-047")
        self.assertEqual(ids[i - 1], "DEF-046")
        self.assertIn("terms-refund-86", DEFECTS["defects"][i]["marker"])
if __name__ == "__main__":
    unittest.main()
