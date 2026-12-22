"""Story 104: chatbot Confirm ticket mobile repair (DEF-065).

QA 51046280207 (351/352): only mobile-light chatbot-plugin-92
failed, confirmVisible false, confirmRect [0,0,0,0] with the
panel at max height [18,8,378,716] in 390x844. A zero rect
means not rendered, not below a fold. Confirm was the last
item inside the shrinkable scrollable form row, with no
display rule of its own, and any send answer could re-hide it.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
PHP = (R / "wp-content/plugins/chilly-chatbot"
       / "chilly-chatbot.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-104-chatbot-confirm-mobile.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
CSS = PHP[PHP.index("function chilly_chatbot_css"):]
CSS = CSS[:CSS.index("function chilly_chatbot_js")]
JS = PHP[PHP.index("function chilly_chatbot_js"):]
class Story104(unittest.TestCase):
    def test_confirm_pinned_panel_row_outside_form(self):
        self.assertIn("DEF-065", STORY)
        self.assertIn("51046280207", STORY)
        self.assertIn("[0,0,0,0]", STORY)
        # Markup: form closes before Confirm, Confirm is the
        # last panel child, still a plain button, still hidden.
        widget = PHP[PHP.index("function chilly_chatbot_widget"):]
        widget = widget[:widget.index("add_action( 'wp_footer'")]
        self.assertLess(widget.index("'</form>'"),
                        widget.index("chilly-ai-confirm"))
        self.assertIn(
            "'<button type=\"button\" class=\"chilly-ai-confirm\""
            " hidden>'", widget)
        self.assertNotIn("chilly-ai-confirm\" hidden>'\n\t\t. "
                         "esc_html__( 'Confirm ticket', "
                         "'chilly-chatbot' ) . '</button>'\n\t\t. "
                         "'</form>", widget)
        # Panel grid gains a pinned auto row for Confirm; the
        # log and form rows keep shrinking and scrolling.
        self.assertIn("grid-template-rows:auto minmax(48px,1fr) "
                      "minmax(0,auto) auto;", CSS)
        self.assertIn(".chilly-ai-log{min-height:0;overflow-y:auto",
                      CSS)
        self.assertIn(".chilly-ai-form{display:grid;gap:8px;"
                      "min-height:0;overflow-y:auto", CSS)
        self.assertIn("max-height:min(720px,calc(100dvh - 136px))",
                      CSS)
    def test_confirm_display_explicit_shown_and_hidden(self):
        # Shown and hidden display are stated, not left to the
        # browser default for a button with no display rule.
        self.assertIn(".chilly-ai-panel>.chilly-ai-confirm"
                      "{display:block;width:100%;"
                      "box-sizing:border-box}", CSS)
        self.assertIn(".chilly-ai-panel>.chilly-ai-confirm[hidden]"
                      "{display:none}", CSS)
        self.assertIn(".chilly-ai-send,.chilly-ai-confirm"
                      "{min-height:44px", CSS)
        self.assertIn(".chilly-ai-panel[hidden]{display:none}", CSS)
    def test_only_newest_send_changes_confirm(self):
        # A late earlier answer cannot re-hide Confirm or clear
        # the pending message; stale failures are ignored too.
        self.assertIn("pending='',seq=0;", JS)
        self.assertIn("function send(message,mode){var mine=++seq;",
                      JS)
        self.assertIn("if(mine!==seq)return;\n"
                      "root.setAttribute('data-external-send'", JS)
        self.assertIn(".catch(function(){if(mine!==seq)return;", JS)
        # The app still reveals and focuses Confirm itself.
        branch = JS[JS.index("d.type==='ticket_confirm'"):]
        self.assertLess(branch.index("confirm.hidden=false"),
                        branch.index("confirm.scrollIntoView"))
        self.assertIn("confirm.focus({preventScroll:true})", JS)
        self.assertIn("else{confirm.hidden=true;pending='';}", JS)
    def test_qa_requires_truly_visible_no_qa_scroll(self):
        for needle in ("confirmHidden:", "confirmDisplay:",
                       "confirmCount:", "confirmVisible:",
                       "confirmRect:", "panelRect:", "viewport:",
                       "getComputedStyle(c).display !== \"none\"",
                       "r.height >= 44 && r.width >= 44",
                       "r.top >= pr.top && r.bottom <= pr.bottom",
                       "r.left >= pr.left && r.right <= pr.right",
                       "elementFromPoint",
                       "aiConfirm.confirmVisible === true",
                       "if (aiConfirm.confirmVisible) {",
                       'await page.click(".chilly-ai-confirm")',
                       ".slice(0, 1200)"):
            self.assertIn(needle, QA)
        # QA never scrolls Confirm into view to mask the defect.
        self.assertNotIn("scrollIntoView", QA)
        # Earlier chatbot-plugin-92 assertions stay as strong.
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
    def test_security_surface_unchanged(self):
        # No endpoint, auth, consent, secret, money or dry-run
        # weakening, and no external send added.
        for needle in ("register_rest_route( 'chilly-chatbot/v1', "
                       "'/ask'",
                       "wp_verify_nonce", "Consent is required",
                       "chilly_chatbot_rate_limited",
                       "'enabled' => false", "'dry_run' => true",
                       "manage_options",
                       "Dry-run: no ticket was created and "
                       "nothing was sent"):
            self.assertIn(needle, PHP)
        self.assertEqual(PHP.count("wp_remote_post("), 2)
        self.assertNotIn("wp_mail(", PHP)
    def test_version_and_def065_recorded(self):
        self.assertIn(" * Version: 0.1.5", PHP)
        self.assertIn("define( 'CHILLY_CHATBOT_VERSION', '0.1.5' )",
                      PHP)
        self.assertNotIn("0.1.4", PHP)
        for old in ("test_story95_chatbot_qa_repair.py",
                    "test_story100_chatbot_confirm_visible.py",
                    "test_story101_saily_mirror_homepage.py"):
            self.assertIn("0.1.5", (R / "tests" / old).read_text())
            self.assertNotIn("0.1.4", (R / "tests" / old).read_text())
        self.assertIn("Story ask: does Story 104", STORY)
        acdsp = STORY[STORY.index("## Ask Check Decide Save Pick"):]
        self.assertNotRegex(acdsp, r"<[a-z/][^>]*>")
        self.assertIn("first-pass checklist from story 93",
                      STORY.lower())
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-065")
        self.assertEqual(ids[i - 1], "DEF-064")
        self.assertEqual(ids[i + 1], "DEF-066")  # Story 105
        self.assertIn("51046280207", DEFECTS["defects"][i]["name"])
        self.assertIn("confirmVisible",
                      DEFECTS["defects"][i]["marker"])
        self.assertEqual(
            DEFECTS["defects"][i]["test"],
            "tests/test_story104_chatbot_confirm_mobile.py")
if __name__ == "__main__":
    unittest.main()
