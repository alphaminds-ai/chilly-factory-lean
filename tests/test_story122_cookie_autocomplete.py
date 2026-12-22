"""Story 122: cookie consent and autocomplete guards."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
class Story122(unittest.TestCase):
    def test_endpoint_guards(self):
        php = (R / "wp-content/plugins/chilly-autocomplete/chilly-autocomplete.php").read_text()
        main = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
        for needle in ("chilly/v1", "/autocomplete", "maxLength' => 80",
                       "currency_unavailable", "min_price'] <= 0",
                       "array_slice( $scored, 0, 8 )",
                       "chilly_vanilla_destinations_deduped()",
                       'role="combobox"', 'toolname="search_destinations"'):
            self.assertIn(needle, php + main)
        self.assertNotIn("wholesale", php.split("chilly_vanilla_autocomplete")[1][:2000].lower())
        theme = R / "wp-content/themes/chilly-vanilla"
        self.assertIn("data-cookie-consent", (theme / "functions.php").read_text())
        js = (theme / "assets/autocomplete.js").read_text()
        for needle in ("AbortController", "ArrowDown", "Escape",
                       "textContent", "touchend", "aria-activedescendant"):
            self.assertIn(needle, js)
        self.assertNotIn("innerHTML", js)
        qa = (R / "qa-uiux/run.mjs").read_text()
        self.assertIn("ac.gap >= 12", qa)
        self.assertIn("test2.blackbyte.net", qa)
        defects = json.loads((R / "policy/defects.json").read_text())["defects"]
        by_id = {d["id"]: d for d in defects}
        self.assertEqual(by_id["DEF-081"]["test"],
                         "tests/test_story122_cookie_autocomplete.py")
if __name__ == "__main__":
    unittest.main()
