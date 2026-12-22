# Story 95 — Chatbot QA repair (DEF-056)
Risk: standard (customer-facing widget script order, QA
selector precision; no endpoint, secret, money or auth change).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy.
Defect: main QA run 51012863087 on head bbe3ab1 reported
TOTAL 228 PASS 224 FAIL 4. Every view (desktop-light,
desktop-dark, mobile-light, mobile-dark) failed with the same
view-exception: page.check timed out after 30000ms waiting
for locator .chilly-ai-consent-box, which resolved to the
required consent checkbox. The exception screenshots show the
Ask Chilly button with no panel open. Diagnosis from the QA
log, the artifact screenshots and the test2 home page source:
this is not an overlay intercepting a terms or plan checkbox.
The Story 92 inline script is printed by WordPress footer
scripts before the wp_footer widget markup exists, so its
first querySelector for .chilly-ai finds nothing, the script
returns, and no click handler is ever attached. Clicking Ask
Chilly therefore never opens the panel, the consent checkbox
stays inside the hidden panel, and page.check correctly
refuses to check an invisible box until it times out. The
guided Help widget works because its script file is deferred.
DEF-056.
- requires-1: the chatbot widget script initialises only
  when the widget markup exists. Initialisation is wrapped
  in a named init function that runs on DOMContentLoaded
  while the document is still loading and runs immediately
  otherwise, so a click on Ask Chilly opens the panel no
  matter where WordPress prints the inline script relative
  to the footer markup. No handler behaviour changes: toggle,
  Escape close with focus return, consent gate, textContent
  answers and server citations stay as Story 92 shipped.
- requires-2: closed by default must not block page clicks.
  The panel carries an explicit hidden rule so a closed
  panel is display none, and the fixed widget container is
  pointer-events none with pointer-events auto only on the
  Ask Chilly button and on the open panel, so the closed
  widget can never intercept a click meant for the page
  beneath it, including terms or plan controls.
- requires-3: QA clause chatbot-plugin-92 checks the
  specific visible consent checkbox and nothing weaker. QA
  first records the closed default in every view: panel
  hidden, computed display none, aria-expanded false. QA
  then clicks Ask Chilly, waits for the consent checkbox
  inside the not-hidden panel to be visible, reads consent
  required and unchecked from that same scoped checkbox,
  and page.check uses that scoped visible selector. Every
  existing chatbot-plugin-92 assertion stays, the closed
  default joins the pass condition, and the detail keeps
  the closed-default evidence inside the 1000 slice.
- ensures-1: plugin version bumps to 0.1.1 in the header and
  the version constant together, so caches and the asset
  version move with the repair.
- ensures-2: DEF-056 is recorded in policy/defects.json
  after DEF-054 with its clause, test and QA marker. If a
  Story 94 pull request carrying DEF-055 appears, this lane
  avoids its files and rebases so DEF-055 lands before
  DEF-056; at branch time no Story 94 pull request was open.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, no QA assertion weakened or removed, consent
  still required and unchecked by default, no secret in
  chat, code, logs or records.
- failure-1: if the panel still does not open, QA fails
  closed: the visible-checkbox wait times out and the
  closed-default evidence is in the detail. Rollback is
  reverting this story; no data is written and no plugin
  state changes.
- forbidden-1: checking a hidden checkbox by force, removing
  or loosening any QA assertion, auto-checking consent,
  opening the panel by default, covering page controls with
  the closed widget, and live deploy or merge from this lane.
| requires-1 | test:tests/test_story95_chatbot_qa_repair.py::test_widget_init_waits_for_markup |
| requires-2 | test:tests/test_story95_chatbot_qa_repair.py::test_closed_widget_cannot_block_clicks |
| requires-3 | test:tests/test_story95_chatbot_qa_repair.py::test_qa_checks_specific_visible_consent |
| ensures-1 | test:tests/test_story95_chatbot_qa_repair.py::test_version_bumped_together |
| ensures-2 | test:tests/test_story95_chatbot_qa_repair.py::test_def056_recorded |
| invariants-1 | test:tests/test_story95_chatbot_qa_repair.py::test_qa_checks_specific_visible_consent |
| failure-1 | test:tests/test_story95_chatbot_qa_repair.py::test_qa_checks_specific_visible_consent |
| forbidden-1 | test:tests/test_story95_chatbot_qa_repair.py::test_closed_widget_cannot_block_clicks |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 95.
Story ask: does Story 95 repair the QA 51012863087 chatbot
consent timeout in all 4 views at the exact head?
- ASK: each gate names its question, who is asked, Story 95, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-056 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
