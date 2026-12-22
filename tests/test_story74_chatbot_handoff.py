"""Story 74: chatbot to support ticket handoff (DEF-035).

PHP/JS are not executed here. Shape assertions tie the code to the
contract, following the existing test pattern in this repo. The
handoff must reuse the Story 19 support handler and the Story 66
rate counter: no duplicate endpoint, counter or ticket store.
"""
import json, pathlib, re, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
JS = (R / "wp-content/themes/chilly-lean/assets/chatbot.js").read_text()
CSS = (R / "wp-content/themes/chilly-lean/style.css").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-74-chatbot-handoff.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
HANDLER = P.split("function chilly_support_ticket")[1].split("function chilly_chatbot")[0]
CHAT = P.split("function chilly_chatbot")[1].split("function chilly_seo_meta")[0]
SUPPORT = P.split("function chilly_support_shortcode")[1].split("function chilly_db_last_error")[0]

class Story74(unittest.TestCase):
    def test_handoff_reuses_existing_handler(self):
        # One handler, one action name, both forms post to it.
        self.assertEqual(P.count("function chilly_support_ticket"), 1)
        self.assertEqual(P.count("add_action( 'admin_post_nopriv_chilly_support_ticket'"), 1)
        self.assertEqual(P.count('value="chilly_support_ticket"'), 3)  # support + chatbot + refund (Story 86)
        self.assertIn("check_admin_referer( 'chilly_support' )", HANDLER)
        self.assertEqual(CHAT.count("wp_nonce_field( 'chilly_support'"), 1)
        self.assertIn("'post_status' => 'private'", HANDLER)
        # No second ticket store or endpoint invented for the chatbot.
        self.assertEqual(P.count("'Support ticket: '"), 1)
        self.assertNotIn("chilly_chatbot_ticket", P)
        self.assertNotIn("wp_ajax", CHAT)
        # Handoff renders only where the support handler accepts tickets.
        self.assertIn("if ( chilly_catalogue_host_ok() )", CHAT)
    def test_rate_limit_reused_not_duplicated(self):
        self.assertEqual(P.count("function chilly_support_rate_count"), 1)
        self.assertIn("$count = chilly_support_rate_count( $ip )", HANDLER)
        self.assertIn("$valid && $count <= 5", HANDLER)
        # Chatbot adds no counter of its own; source cannot raise the limit.
        self.assertNotIn("rate_count", CHAT)
        self.assertNotIn("chilly_support_rate_", CHAT)
        self.assertNotIn("support_source", HANDLER.split("$count =")[0].split("$valid =")[1])
    def test_consent_required_server_side(self):
        # Both forms carry the same explicit, unchecked consent box.
        for block in (SUPPORT, CHAT):
            self.assertIn('name="support_consent" value="1" required', block)
            self.assertNotIn('name="support_consent" value="1" required checked', block)
        self.assertIn("support_consent", HANDLER)
        self.assertIn("'1' === $consent", HANDLER)
        # Consent is part of validity, so no consent means no ticket.
        valid = HANDLER.split("$valid =")[1].split(";")[0]
        self.assertIn("'1' === $consent", valid)
        # Consent and source are recorded on the private ticket only.
        self.assertIn("Consent: yes", HANDLER)
    def test_prefill_topic_and_message_editable(self):
        # Handoff fields exist in the panel with the support field names.
        for field in ('name="support_email"', 'name="support_topic"',
                      'name="support_message"', 'name="honeypot"',
                      'name="support_source" value="chatbot"'):
            self.assertIn(field, CHAT, field)
        for topic in ("Plan help", "Order help", "Refund", "Partner"):
            self.assertIn(topic, CHAT)
        # JS prefills from the user's own last question, editable fields.
        self.assertIn("handoffTopic.value", JS)
        self.assertIn("handoffMessage.value", JS)
        self.assertIn('"Refund"', JS)
        self.assertIn('"Order help"', JS)
        # Prefill never travels in a URL or web storage.
        for banned in ("localStorage", "sessionStorage", "location.search",
                       "support_message=", "document.cookie"):
            self.assertNotIn(banned, JS, banned)
        # User text is set as a field value, never injected as HTML.
        self.assertNotIn("handoffMessage.innerHTML", JS)
    def test_no_ai_claim_no_personal_data_leak(self):
        self.assertIn("Guided links, not AI", CHAT)
        self.assertIn("not AI", CHAT)
        self.assertNotIn("AI assistant", CHAT)
        self.assertNotIn("powered by AI", CHAT + JS)
        # Ticket body: user message, contact email they typed, consent,
        # allowlisted source. No IP, account, order, URL or chat log.
        body = HANDLER.split("'post_content' =>")[1].split(") );")[0]
        for banned in ("$ip", "REMOTE_ADDR", "get_current_user_id",
                       "HTTP_REFERER", "HTTP_USER_AGENT", "order"):
            self.assertNotIn(banned, body, banned)
        self.assertIn("in_array( $source, array( 'support', 'chatbot', 'refund' ), true )", HANDLER)
        # Chatbot markup carries no account/order data hooks.
        for banned in ("get_current_user", "wc_get_orders", "user_email"):
            self.assertNotIn(banned, CHAT, banned)
    def test_mobile_dark_no_overflow(self):
        block = CSS.split("Story 74")[1]
        self.assertIn("var(--chilly-card)", block)
        self.assertIn("var(--chilly-text)", block)
        self.assertIn("var(--chilly-line)", block)
        self.assertIn("box-sizing:border-box", block)
        self.assertIn("min-height:48px", block)
        self.assertIn("@media (max-width:640px)", block)
        self.assertIn("100vw", block)
        # No hard-coded light-only surface in the new block.
        self.assertNotIn("background:#fff", block.lower())
        self.assertNotIn("background:white", block.lower())
    def test_qa_clause_and_defect(self):
        self.assertIn('rec("chatbot-handoff"', QA)
        self.assertIn("support_consent", QA)
        self.assertIn("DEF-035", STORY)
        self.assertIn("issue #111", STORY)
        self.assertIn("chatbot-handoff", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(len(ids), len(set(ids)))  # unique
        self.assertEqual(ids, sorted(ids))  # append order, never exact tail
        i = ids.index("DEF-035")
        self.assertEqual(ids[i - 1], "DEF-034")  # anchored neighbour only
        entry = DEFECTS["defects"][i]
        self.assertEqual(entry["test"], "tests/test_story74_chatbot_handoff.py")
        self.assertIn("chatbot-handoff", entry["marker"])
if __name__ == "__main__":
    unittest.main()
