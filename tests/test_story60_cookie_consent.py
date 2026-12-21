import pathlib, re, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
F = (T / "functions.php").read_text()
JS = (T / "assets/cookie-consent.js").read_text() if (T / "assets/cookie-consent.js").exists() else ""
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
class Story60(unittest.TestCase):
    def test_banner_equal_choice(self):
        for m in ["data-cookie-consent", "Accept optional", "Reject optional",
                  'data-cookie-choice="accepted"', 'data-cookie-choice="rejected"',
                  "/cookies/", "cookie-consent.js"]:
            self.assertIn(m, F)
        css = (T / "style.css").read_text()
        self.assertIn(".chilly-cookie-banner", css)
        btn = re.search(r"\.chilly-cookie-btn\{([^}]*)\}", css)
        self.assertIsNotNone(btn); self.assertIn("min-height:48px", btn.group(1))
        self.assertIn("var(--chilly-card)", css.split(".chilly-cookie-banner")[1][:200])
    def test_choice_persists(self):
        for m in ["chilly_cookie_consent", "180", "SameSite=Lax", "Secure",
                  "chillyConsent", "chilly:consent", "data-cookie-settings"]:
            self.assertIn(m, JS + F)
        self.assertRegex(JS, r"accepted.*rejected|rejected.*accepted")
    def test_no_tracking_before_consent(self):
        gate = P.split("function chilly_affiliate_attribution")[1].split("add_action")[0]
        self.assertIn("chilly_cookie_consent", gate)
        self.assertLess(gate.index("chilly_cookie_consent"), gate.index("setcookie( 'chilly_ref', $value"))
        self.assertIn("'rejected'", gate)
        whole = F + JS + (T / "parts/footer.html").read_text()
        for bad in ["gtag", "googletagmanager", "google-analytics", "fbq(", "connect.facebook"]:
            self.assertNotIn(bad, whole.lower())
        self.assertIn("ref", JS)  # accept on affiliate link reloads once
    def test_cookie_page_and_footer(self):
        for m in ["chilly_lean_cookies", "data-cookie-page", "chilly_ref",
                  "chilly-theme", "chilly-dryrun-cart", "data-cookie-status",
                  "No analytics or advertising cookies"]:
            self.assertIn(m, F)
        foot = (T / "parts/footer.html").read_text()
        self.assertIn("/cookies/", foot); self.assertIn("Cookie settings", foot)
        qa = (R / "qa-uiux/run.mjs").read_text()
        self.assertIn("cookie-consent", qa); self.assertIn("cookie-page", qa)
if __name__ == "__main__": unittest.main()
