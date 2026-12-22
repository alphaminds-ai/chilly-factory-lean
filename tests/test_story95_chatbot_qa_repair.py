"""Story 95: chatbot QA repair (DEF-056).

QA 51012863087: page.check('.chilly-ai-consent-box') timed out
in all 4 views because the Story 92 inline script runs before
the wp_footer widget markup exists, finds no .chilly-ai root,
returns, and never attaches the open handler. The panel stays
hidden and the consent checkbox stays invisible.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/chilly-chatbot/chilly-chatbot.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-95-chatbot-qa-repair.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
VISIBLE_CONSENT = ".chilly-ai-panel:not([hidden]) .chilly-ai-consent-box"
class Story95(unittest.TestCase):
    def test_widget_init_waits_for_markup(self):
        self.assertIn("DEF-056", STORY)
        self.assertIn("51012863087", STORY)
        # Init is a named function, deferred until the markup exists.
        self.assertIn("function chillyAiInit(){", PHP)
        self.assertIn("document.readyState==='loading'", PHP)
        self.assertIn(
            "document.addEventListener('DOMContentLoaded',chillyAiInit)",
            PHP)
        self.assertIn("}else{chillyAiInit();}", PHP)
        # The root lookup happens inside init, never at parse time
        # before the footer markup: init is defined before the
        # lookup and the lookup is not the script's first statement.
        js = PHP[PHP.index("function chilly_chatbot_js"):]
        self.assertLess(js.index("function chillyAiInit(){"),
                        js.index("document.querySelector('.chilly-ai')"))
        self.assertNotIn("(function(){var root=document.querySelector",
                         PHP)
        # Story 92 handler behaviour is unchanged.
        for needle in ("toggle(panel.hidden)", "Escape",
                       "consent.checked", "textContent",
                       "Please tick the consent box first."):
            self.assertIn(needle, PHP)
    def test_closed_widget_cannot_block_clicks(self):
        # Closed panel is explicitly display none.
        self.assertIn(".chilly-ai-panel[hidden]{display:none}", PHP)
        # Fixed container never intercepts page clicks; only the
        # button and the open panel take pointer events.
        self.assertIn(".chilly-ai{position:fixed;right:12px;bottom:72px;"
                      "z-index:9990;color:#101418;pointer-events:none}",
                      PHP)
        self.assertIn(".chilly-ai-btn,.chilly-ai-panel"
                      "{pointer-events:auto}", PHP)
        # Panel still ships hidden and consent unchecked.
        self.assertIn('class="chilly-ai-panel" hidden', PHP)
        self.assertNotIn('class="chilly-ai-consent-box" required checked',
                         PHP)
    def test_qa_checks_specific_visible_consent(self):
        # Closed default recorded before opening, every view.
        self.assertIn("aiClosedDefault", QA)
        self.assertIn('getComputedStyle(document.querySelector('
                      '".chilly-ai-panel")).display === "none"', QA)
        self.assertIn('getAttribute("aria-expanded") === "false"', QA)
        # Wait for, read, and check the one visible consent box
        # inside the open panel; never the bare class selector.
        self.assertIn(
            f'page.waitForSelector("{VISIBLE_CONSENT}", '
            '{ state: "visible" })', QA)
        self.assertIn(f'page.check("{VISIBLE_CONSENT}")', QA)
        self.assertNotIn('page.check(".chilly-ai-consent-box")', QA)
        self.assertNotIn("force: true", QA)
        # Closed default joins the pass condition; nothing weakened.
        self.assertIn('rec("chatbot-plugin-92"', QA)
        for needle in ("aiClosedDefault", "aiOpen.open",
                       "aiOpen.consent && !aiOpen.consentChecked",
                       'aiOpen.dryRun === "1"', "aiConfirm.citations >= 1",
                       'aiDone.externalSend === "0"',
                       "aiDone.overflow <= 1",
                       "aiDone.theme === view.scheme", "aiClosed",
                       "Dry-run: no ticket was created and nothing "
                       "was sent"):
            self.assertIn(needle, QA)
    def test_version_bumped_together(self):
        self.assertIn(" * Version: 0.1.4", PHP)
        self.assertIn("define( 'CHILLY_CHATBOT_VERSION', '0.1.4' )", PHP)
        self.assertNotIn("0.1.1", PHP)
    def test_def056_recorded(self):
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        self.assertIn("DEF-056", ids)
        entry = DEFECTS["defects"][ids.index("DEF-056")]
        self.assertEqual(entry["test"],
                         "tests/test_story95_chatbot_qa_repair.py")
        self.assertIn("51012863087", entry["name"])
        self.assertIn("chatbot-plugin-92", entry["marker"])
        self.assertIn("closed", entry["marker"])
if __name__ == "__main__":
    unittest.main()
