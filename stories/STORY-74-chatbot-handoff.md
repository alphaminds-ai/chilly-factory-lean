# Story 74 — Chatbot to support ticket handoff (issue #111, DEF-035)
Risk: high
Approval: builder does not merge or apply the policy label; green
auto-approve stays with the coordinator lane after independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Audit (main ead5a9b): the guided chatbot (Story 19) is deterministic
guided links, labelled "Guided links, not AI", with no order or
account data, and it only links to the support page. The support
ticket already exists there: one handler, nonce, honeypot, private
ticket post, signed reference redirect, and the Story 66 atomic IP
rate counter at 5 per hour. The gap (DEF-035, next after DEF-034
verified on main) is the handoff itself: from the chatbot the user
must leave, retype topic and message on another page, and no consent
to create the ticket is captured anywhere. Duplicating a second
endpoint, counter or ticket store for the chatbot would fork the
rate limit and the private store, so this story reuses all three.
Choice: an embedded handoff form in the chatbot panel posting to the
existing handler with the existing field names. Topic and message
are prefilled in the browser from the user's own last question and
stay editable before submit; nothing is prefilled through a URL or
web storage, so no personal data rides in a link, log or referrer.
- requires-1: the chatbot panel offers Create a support ticket without leaving the page, posting to the existing chilly_support_ticket handler with its nonce and honeypot; there is exactly one ticket handler, one private ticket store and no new AJAX or REST endpoint.
- ensures-1: topic and message are prefilled from the user's own last typed question (refund, order, partner or plan help) into editable fields the user reviews before submitting, and the handoff also works with no question asked; prefill never travels in a URL, cookie or web storage.
- ensures-2: explicit consent is required: an unchecked required consent checkbox on both the chatbot handoff and the support form, enforced server-side as part of ticket validity, and consent plus the allowlisted source (support or chatbot) are recorded on the private ticket only.
- ensures-3: the existing rate limit is reused unchanged: the same chilly_support_rate_count atomic IP counter at 5 per hour covers support page and chatbot together, the chatbot adds no counter of its own, and the source value cannot raise or bypass the limit.
- ensures-4: the handoff works on mobile and in dark mode in all 4 QA views: theme tokens only, 48px targets, panel and form fit the viewport with no horizontal overflow, and the existing chatbot open, answer and close behaviour is unchanged.
- invariants-1: guided helper stays labelled not AI with no AI claim anywhere; test2 only, dry-run ON, live parked, unknown never PASS, no secret values in code, logs or records, skipped deploy is not Done.
- failure-1: missing consent, honeypot hit, invalid email, topic or message, unknown source value or an over-limit counter all fail the same generic rejected redirect with no ticket created and no reason leaked; rollback is reverting this story and redeploying previous main, after which the support page form works as before and tickets already created stay private.
- forbidden-1: personal data beyond what the user types and reviews (no IP, account, order, page URL, user agent or chat log attached to the ticket), prefill in URLs or storage, an AI claim, a duplicate endpoint, counter or ticket store, secrets, live changes, builder self-labelling or merging.
| requires-1 | test:tests/test_story74_chatbot_handoff.py::test_handoff_reuses_existing_handler |
| ensures-1 | test:tests/test_story74_chatbot_handoff.py::test_prefill_topic_and_message_editable |
| ensures-2 | test:tests/test_story74_chatbot_handoff.py::test_consent_required_server_side |
| ensures-3 | test:tests/test_story74_chatbot_handoff.py::test_rate_limit_reused_not_duplicated |
| ensures-4 | test:tests/test_story74_chatbot_handoff.py::test_mobile_dark_no_overflow |
| invariants-1 | test:tests/test_story74_chatbot_handoff.py::test_no_ai_claim_no_personal_data_leak |
| failure-1 | test:tests/test_story74_chatbot_handoff.py::test_consent_required_server_side |
| forbidden-1 | test:tests/test_story74_chatbot_handoff.py::test_no_ai_claim_no_personal_data_leak |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 74.
Story ask: does Story 74 let a user create a support ticket from the guided chatbot with editable prefilled topic and message, explicit consent and the existing shared rate limit, with no AI claim and no personal data leak, on mobile and dark, at the exact head?
- ASK: each gate names its question, who is asked, Story 74, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-035 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
QA clause: chatbot-handoff added beside the existing chatbot and chatbot-close clauses in qa-uiux/run.mjs, asserted in all 4 views (desktop and mobile, light and dark): after asking about a refund the handoff form is present in the panel with topic prefilled to Refund, message prefilled from the question, consent checkbox present and unchecked, guided not-AI label visible, and no horizontal overflow. The QA clause never submits the form, so no ticket is created by QA. Unknown never PASS.
