"""Story 62: help search on existing /support/ page, real routes only."""
import pathlib, re, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
F = (T / "functions.php").read_text()
JS = (T / "assets/help-search.js").read_text()
CSS = (T / "style.css").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
PLUGIN = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
FOOTER = (T / "parts/footer.html").read_text()
HEADER = (T / "parts/header.html").read_text()
CHAT = (T / "assets/chatbot.js").read_text()
FAQ = (T / "patterns/steps-faq.php").read_text()
# Route -> evidence it already exists outside the Story 62 topic list.
ROUTES = {
    "/compatibility/": F.split("Story 62")[0],       # Story 57 virtual route
    "/cookies/": F.split("Story 62")[0],             # Story 60 virtual route
    "/install/": F.split("Story 62")[0] + FOOTER,             # Story 63 virtual route
    "/hotspot-guide/": F.split("Story 62")[0],        # Story 82 virtual route
    "/refund-policy/": PLUGIN + FOOTER + CHAT,       # parity page
    "/terms/": PLUGIN + FOOTER,
    "/privacy-policy/": PLUGIN + FOOTER,
    "/#faq": HEADER + FOOTER,                        # help centre anchor
    "/shop/": FOOTER + CHAT,
    "/login/": PLUGIN + FOOTER,                      # login page shortcode
    "/cart/": FOOTER + F.split("Story 62")[0],
    "/support/#chilly-support-form": PLUGIN,         # anchored support form
}
class Story62(unittest.TestCase):
    def test_topics_link_only_to_existing_routes(self):
        block = F.split("function chilly_lean_help_search")[1].split("add_shortcode")[0]
        listed = re.findall(r"\), '(/[^']*)', __\(", block)
        self.assertEqual(sorted(listed), sorted(ROUTES), listed)
        for route, evidence in ROUTES.items():
            base = route.split("#")[0] or "/"
            self.assertIn(base if base != "/" else "/#faq", evidence, route)
        self.assertIn('id="chilly-support-form"', PLUGIN)
        self.assertIn('"anchor":"faq"', FAQ)
    def test_filter_logic_executed(self):
        node = shutil.which("node")
        self.assertIsNotNone(node, "node required, unknown is not PASS")
        code = r'''
const fs = require("fs"), vm = require("vm");
const sandbox = { console, document: { querySelector: () => null } };
sandbox.window = sandbox;
vm.runInNewContext(fs.readFileSync(
  "wp-content/themes/chilly-lean/assets/help-search.js", "utf8"), sandbox);
const m = sandbox.window.chillyHelpSearch.matches;
const eq = (got, want, label) => { if (got !== want)
  throw new Error(label + ": " + got + " != " + want); };
eq(m("refund policy money back", "refund"), true, "single word");
eq(m("refund policy money back", "REFUND money"), true, "case + multi-word");
eq(m("refund policy", "refund cookies"), false, "every word must match");
eq(m("cookies consent", ""), true, "empty matches all");
eq(m("cookies consent", "   "), true, "blank matches all");
eq(m("phone compatibility esim", "zzzznope"), false, "no match");
eq(m("", "refund"), false, "empty topic never matches a query");
console.log("help filter OK");'''
        out = subprocess.run([node, "-e", code], cwd=R, capture_output=True, text=True)
        self.assertEqual(out.returncode, 0, out.stderr + out.stdout)
        self.assertIn("help filter OK", out.stdout)
    def test_markup_accessibility_and_wiring(self):
        for marker in ['data-help-search="live"', 'for="chilly-help-input"',
                       'id="chilly-help-input"', 'type="search"',
                       "data-help-clear", "Clear search", 'aria-live="polite"',
                       "data-help-count", "data-help-empty",
                       "No help topic matches your search",
                       "open a support ticket", "is_page( 'support' )",
                       "chilly-lean-help-search", "assets/help-search.js"]:
            self.assertIn(marker, F)
        for marker in ['addEventListener("input"', "Escape", "input.focus()",
                       "help topic", "empty.hidden = shown !== 0"]:
            self.assertIn(marker, JS)
        self.assertNotIn("fetch(", JS)
        self.assertIn(".chilly-help-input{flex:1 1 220px;min-width:0;min-height:48px", CSS)
        self.assertIn(".chilly-help-clear{min-height:48px", CSS)
        self.assertIn(".chilly-help-list a{display:grid", CSS)
        self.assertIn("min-height:48px;align-content:center", CSS)
        self.assertIn("a:focus-visible,button:focus-visible,input:focus-visible", CSS)
        self.assertIn('"help-search"', QA)
    def test_no_invented_claims(self):
        block = F.split("Story 62: help centre search")[1]
        self.assertIn("Guided links, not AI", block)
        self.assertIn("no payment is taken, no eSIM is provisioned", block)
        for banned in ["24/7", "guaranteed", "instant refund", "AI assistant",
                       "live chat", "response within"]:
            self.assertNotIn(banned, block + JS)
if __name__ == "__main__":
    unittest.main()
