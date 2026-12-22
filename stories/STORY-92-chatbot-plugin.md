# Story 92 — Separate grounded chatbot plugin (DEF-053)
Risk: high (new plugin, REST endpoint, secret settings, external
AI and ticket webhook interfaces, customer-facing widget).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy.
Direction: Sohail asked for a separate categorized plugin at
wp-content/plugins/chilly-chatbot answering customer questions
naturally based only on website information. The OpenAI
compatible API key is entered by Sohail in admin settings only,
never in chat, code or logs. A free SaaS ticketing provider is
integrated later through hooks; no ticketing system is built.
- requires-1: proper plugin header with Requires at least,
  Requires PHP 8.3, WooCommerce requires and tested, HPOS
  compatibility declaration, text domain, ABSPATH guard,
  activation and deactivation hooks, and uninstall.php deleting
  only this plugin options and rate-limit transients.
- requires-2: settings page behind manage_options with nonce
  and capability checks. API key and webhook secret are password
  fields stored in non-autoloaded options, never rendered back,
  shown only as configured yes or no, blank keeps the value and
  a nonce checked clear action exists. Base URL and webhook URL
  are https allowlist validated, model is bounded, enabled
  defaults off and dry-run defaults on.
- requires-3: retrieval is server side over published,
  non-password-protected products (WooCommerce hidden visibility
  exclude-from-search and exclude-from-catalog excluded in the
  query and per post), product categories and pages only, with bounded excerpts and
  fine-print meta included only when present. Context carries
  source titles and same-site urls. No relevant source means an
  honest unknown with support guidance and no AI call. No key
  or dry-run means a labelled guided fallback, never fake AI.
- requires-4: the AI call is wp_remote_post to the configured
  OpenAI compatible chat completions path with timeout, low
  temperature, bounded tokens, redirection 0 and
  reject_unsafe_urls true (same on the ticket webhook, so the
  API key and ticket payload are never forwarded on a redirect
  or to an unsafe address), and a system prompt limiting
  answers to the sources with citations, refusing unknown and
  personal data. Sources and question are delimited as
  untrusted data the model must never obey as instructions.
  Responses are validated and bounded; non-source full urls,
  markdown links, bare domains and email addresses are
  stripped, and output is textContent in the browser with
  citations from server sources only.
- requires-5: REST endpoint checks nonce, consent, message
  length cap and a per hashed IP rate limit with expiring
  transients. No chat is stored by default. The widget consent
  names both the AI provider and, for a ticket, sharing the
  message and email with the configured ticket provider and
  emailing the customer about the ticket; it carries privacy
  text and warns against secrets.
- requires-6: ticket keywords ask confirmation in the widget
  unless the customer explicitly asks to create a ticket. On
  confirmation the plugin fires the chilly_chatbot_ticket_requested
  action and the chilly_chatbot_ticket_provider_result filter,
  or posts a signed bounded webhook when configured; a webhook
  without a signing secret is refused and nothing is posted. With no
  provider it says so honestly and creates nothing. The
  chilly_chatbot_ticket_email action fires only when a provider
  returns a ticket id and the customer gave an email with
  consent. The plugin itself sends no email and builds no
  internal ticket store. Dry-run fires nothing external.
- ensures-1: the existing guided Help widget is untouched. The
  new Ask Chilly widget renders by footer or shortcode only
  when enabled or in test2 dry-run preview, with accessible
  labels, Escape closing with focus return, citations list,
  and mobile, desktop, light and dark styling without overflow.
  The main plugin activates the chatbot plugin on test2 only so
  the dry-run preview renders after deploy; other hosts are
  untouched and defaults stay disabled and dry-run.
- ensures-2: staging deploy uploads wp-content/plugins/chilly-chatbot
  beside the example plugins and chilly-lean theme, test2 only.
- ensures-3: QA clause chatbot-plugin-92 runs in all 4 views:
  widget opens, consent required and unchecked, dry-run marker,
  cited guided fallback without a key, honest unknown, ticket
  confirmation prompt, confirm gives the dry-run no ticket and
  nothing sent message, external send marker stays 0, Escape
  closes with focus return, overflow and theme checked. This
  clause assumes test2 stays dry-run with no key configured;
  enabling live AI is a later Sohail decision with a QA update.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, no invented claim, no secret in chat, code, logs
  or rendered settings, no chat storage by default, no internal
  ticketing system, no email sent by this plugin.
- failure-1: AI, webhook or provider failure gives the labelled
  guided fallback or an honest no provider message, never a
  guessed answer or a claimed ticket. Rollback is reverting
  this story and deactivating the plugin; uninstall removes
  only its own options and rate-limit transients.
- forbidden-1: inventing facts beyond published site content,
  citing draft or off-site sources, rendering or logging the
  API key or webhook secret, external sends in dry-run,
  building an internal ticketing system, weakening any QA
  clause, and live deploy or merge from this lane.
| requires-1 | test:tests/test_story92_chatbot.py::test_plugin_header_and_lifecycle |
| requires-2 | test:tests/test_story92_chatbot.py::test_settings_secrets_never_rendered |
| requires-3 | test:tests/test_story92_chatbot.py::test_grounded_retrieval_and_unknown |
| requires-4 | test:tests/test_story92_chatbot.py::test_llm_call_bounded_and_cited |
| requires-5 | test:tests/test_story92_chatbot.py::test_rest_nonce_consent_rate_limit |
| requires-6 | test:tests/test_story92_chatbot.py::test_ticket_hook_no_internal_system |
| ensures-1 | test:tests/test_story92_chatbot.py::test_widget_accessible_and_preview |
| ensures-2 | test:tests/test_story92_chatbot.py::test_deploy_includes_chatbot_plugin |
| ensures-3 | test:tests/test_story92_chatbot.py::test_qa_clause_chatbot_plugin_92 |
| invariants-1 | test:tests/test_story92_chatbot.py::test_ticket_hook_no_internal_system |
| failure-1 | test:tests/test_story92_chatbot.py::test_grounded_retrieval_and_unknown |
| forbidden-1 | test:tests/test_story92_chatbot.py::test_settings_secrets_never_rendered |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 92.
Story ask: does Story 92 add the separate grounded chatbot
plugin in dry-run on test2 with no external send, at exact head?
- ASK: each gate names its question, who is asked, Story 92, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-053 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
