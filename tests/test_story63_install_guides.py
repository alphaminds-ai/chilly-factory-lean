"""Story 63: /install/ guide, honest dry-run, no invented plan facts."""
import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
F = (T / "functions.php").read_text()
CSS = (T / "style.css").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
FOOTER = (T / "parts/footer.html").read_text()
BLOCK = F.split("Story 63: eSIM install guides")[1].split("Story 82 (DEF-043)")[0]
HELP = F.split("function chilly_lean_help_search")[1].split("add_shortcode")[0]
class Story63(unittest.TestCase):
    def test_route_and_wiring(self):
        for marker in ['data-install-guides="live"', "'install' !== $path",
                       "chilly_lean_install_page", "chilly_install_guides",
                       "template_redirect', 'chilly_lean_install_page"]:
            self.assertIn(marker, BLOCK)
        # Story 59 class: parts rendered before wp_head().
        self.assertLess(BLOCK.index('do_blocks'), BLOCK.index('wp_head()'))
        self.assertEqual(F.count("'/install/'"), 3)  # help + Story 82 + Story 105 guides
        self.assertIn("'/install/'", HELP)
        self.assertIn('href="/install/"', FOOTER)
        self.assertIn('"install-guides"', QA)
        self.assertIn(".chilly-install{padding:40px 24px 56px", CSS)
        self.assertIn(".chilly-install-link{display:inline-flex", CSS)
        self.assertIn("min-height:48px", CSS.split(".chilly-install-link")[1])
        self.assertIn("overflow-wrap:anywhere", CSS.split("Story 63")[1])
        for banned in ["<form", "<input", "<img", "fetch("]:
            self.assertNotIn(banned, BLOCK)
    def test_content_sections(self):
        for marker in ["Before you start", "carrier-unlocked", "support eSIM",
                       "Do not share your EID, IMEI or QR code",
                       "Menu names vary", "/compatibility/",
                       "Install on iPhone", "Mobile Data or Cellular",
                       "Tap Add eSIM", "Install on Android",
                       "Network or Connections", "SIMs or SIM manager",
                       "wording varies by maker",
                       "Scan the QR code if one is provided",
                       "enter the details manually if manual details are provided",
                       "clear label", "After you install",
                       "Choose the new line for mobile data",
                       "only if the fine print for your plan says to",
                       "Not every plan needs the same setting",
                       "No signal? Try these checks", "Restart the phone",
                       "line chosen for mobile data",
                       "plan validity and activation wording in the fine print",
                       "/support/", "Never send your EID, IMEI or QR code"]:
            self.assertIn(marker, BLOCK, marker)
        self.assertEqual(BLOCK.count("Scan the QR code if one is provided"), 2)
        self.assertIn("<h1>", BLOCK)
        self.assertIn("<h2>", BLOCK)
    def test_honesty_no_invented_claims(self):
        for marker in ["checkout is a dry-run", "no payment is taken",
                       "no eSIM is provisioned", "no QR code is delivered yet",
                       "does not promise how delivery will happen",
                       "when a plan is delivered to you"]:
            self.assertIn(marker, BLOCK, marker)
        for banned in ["by email", "we send", "we will send", "in the app",
                       "download the app", "guaranteed", "instant", "24/7",
                       "always turn on", "must turn on data roaming",
                       "5G", "Mbps", "unlimited", "hotspot", "coverage in"]:
            self.assertNotIn(banned, BLOCK, banned)
if __name__ == "__main__":
    unittest.main()
