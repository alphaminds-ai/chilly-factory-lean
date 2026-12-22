"""Story 100: chatbot Confirm ticket visible on mobile (DEF-061).

QA 51030117521 (317/318): only mobile-dark failed, page.click
.chilly-ai-confirm timed out, element is not visible. The panel
was one scrolling box capped at min(70vh, 560px); after three
exchanges the log pushed the form and Confirm below the panel
fold on a 390x844 phone, for QA and for a real user alike.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/chilly-chatbot"
       / "chilly-chatbot.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-100-chatbot-confirm-visible.md").read_text()
OLD95 = (R / "tests/test_story95_chatbot_qa_repair.py").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
CSS = PHP[PHP.index("function chilly_chatbot_css"):]
CSS = CSS[:CSS.index("function chilly_chatbot_js")]
class Story100(unittest.TestCase):
    def test_panel_grid_log_scrolls_form_pinned(self):
        self.assertIn("DEF-061", STORY)
        self.assertIn("51030117521", STORY)
        # Grid panel: header, scrolling log, pinned form, capped
        # to the viewport above the button (dvh with vh fallback).
        for needle in ("display:grid",
                       "grid-template-rows:auto minmax(48px,1fr) "
                       "minmax(0,auto)",
                       "max-height:min(720px,calc(100vh - 136px))",
                       "max-height:min(720px,calc(100dvh - 136px))",
                       "overflow:hidden",
                       ".chilly-ai-log{min-height:0;overflow-y:auto",
                       ".chilly-ai-form{display:grid;gap:8px;"
                       "min-height:0;overflow-y:auto",
                       "overscroll-behavior:contain",
                       "calc(100vw - 24px)"):
            self.assertIn(needle, CSS)
        # The old one-scroll-box cap that hid Confirm is gone.
        self.assertNotIn("max-height:min(70vh,560px)", CSS)
        # Closed panel and pointer rules from Story 95 stay.
        self.assertIn(".chilly-ai-panel[hidden]{display:none}", CSS)
        self.assertIn(".chilly-ai-btn,.chilly-ai-panel"
                      "{pointer-events:auto}", CSS)
        # Confirm keeps a 44px tap target.
        self.assertIn(".chilly-ai-send,.chilly-ai-confirm"
                      "{min-height:44px", CSS)
    def test_confirm_scrolled_into_view_and_focused(self):
        # The app, not QA, reveals Confirm when it appears.
        self.assertIn("confirm.hidden=false;", PHP)
        self.assertIn("confirm.scrollIntoView({block:'nearest'})",
                      PHP)
        self.assertIn("confirm.focus({preventScroll:true})", PHP)
        # Reveal happens in the ticket_confirm branch only.
        branch = PHP[PHP.index("d.type==='ticket_confirm'"):]
        self.assertLess(branch.index("confirm.hidden=false"),
                        branch.index("confirm.scrollIntoView"))
    def test_qa_asserts_confirm_visible_no_qa_scroll(self):
        # QA records rect, panel rect, viewport and hit test,
        # and requires Confirm visibly rendered before clicking.
        for needle in ("confirmVisible:", "confirmRect:",
                       "panelRect:", "viewport:",
                       "elementFromPoint",
                       "r.height >= 44",
                       "r.bottom <= window.innerHeight",
                       "aiConfirm.confirmVisible === true",
                       "if (aiConfirm.confirmVisible) {",
                       'await page.click(".chilly-ai-confirm")'):
            self.assertIn(needle, QA)
        # QA never scrolls Confirm into view to mask the defect.
        self.assertNotIn("scrollIntoView", QA)
        # Existing chatbot-plugin-92 assertions stay as strong.
        for needle in ('rec("chatbot-plugin-92"',
                       "aiClosedDefault",
                       "aiOpen.consent && !aiOpen.consentChecked",
                       'aiOpen.dryRun === "1"',
                       "aiConfirm.prompt",
                       "aiConfirm.citations >= 1",
                       'aiDone.externalSend === "0"',
                       "aiDone.overflow <= 1",
                       "aiDone.theme === view.scheme", "aiClosed",
                       "Dry-run: no ticket was created and "
                       "nothing was sent"):
            self.assertIn(needle, QA)
    def test_plugin_version_bumped_old_test_moved(self):
        self.assertIn(" * Version: 0.1.5", PHP)
        self.assertIn("define( 'CHILLY_CHATBOT_VERSION', '0.1.5' )",
                      PHP)
        self.assertNotIn("0.1.1", PHP)
        self.assertIn('" * Version: 0.1.5"', OLD95)
        self.assertIn("'0.1.5'", OLD95)
        self.assertNotIn('" * Version: 0.1.1"', OLD95)
        self.assertNotIn("define( 'CHILLY_CHATBOT_VERSION', '0.1.1' )", OLD95)
        self.assertIn("Story ask: does Story 100", STORY)
        acdsp = STORY[STORY.index("## Ask Check Decide Save Pick"):]
        self.assertNotRegex(acdsp, r"<[a-z/][^>]*>")
        self.assertIn("first-pass checklist from story 93",
                      STORY.lower())
    def test_def061_recorded(self):
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-061")
        # Story 99 may land first with DEF-060; either tail is
        # correct, a gap or a dropped defect is not.
        self.assertIn(ids[i - 1], ("DEF-059", "DEF-060"))
        self.assertIn("chatbot-plugin-92",
                      DEFECTS["defects"][i]["marker"])
        self.assertIn("confirmVisible",
                      DEFECTS["defects"][i]["marker"])
        self.assertIn("51030117521",
                      DEFECTS["defects"][i]["name"])
        self.assertEqual(DEFECTS["defects"][i]["test"],
                         "tests/test_story100_chatbot_confirm_"
                         "visible.py")
if __name__ == "__main__":
    unittest.main()
