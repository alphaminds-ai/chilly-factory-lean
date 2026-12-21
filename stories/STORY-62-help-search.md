# Story 62 — Help centre search (issue #87)
Approval: Sohail approved proceeding with ready fix/finish/missing no-decision items without
asking; green auto-approve (checks green plus independent reviewer and security PASS on exact
head = policy label, merge, deploy test2; red/FAIL = repair/dead-letter; money, live, secrets
and big decisions still come to him). Dry-run ON, live chilly.red parked, test2 only.
Audit (main 4ea7ddc): no help search exists. Help centre in header/footer links to homepage
/#faq (steps-faq pattern); /support/ is the ticket form only (Story 19); guided chatbot gives
deterministic links, not AI; /compatibility/ (Story 57), /cookies/ (Story 60), refund, terms,
privacy, login, shop and cart routes already exist in theme/plugin code.
Risk: standard (client-side filter over server-rendered links on one existing page; no money,
auth, SQL, storage, or new route; one anchor id added to the existing support form).
- requires-1: search sits on the existing /support/ page above the existing support form; no
  duplicate help page is created and the form keeps working unchanged.
- ensures-1: topics are only real existing help routes: compatibility, cookies/settings,
  refund, terms, privacy, common questions/guided help, destination search, account/login,
  cart/checkout dry-run honesty, and the support ticket form; every listed route is verified
  against other theme/plugin code, and a broken or unknown route is never listed.
- ensures-2: typing filters live (every typed word must match title, summary or keywords),
  clear button and Escape restore the full list, result count is announced with aria-live,
  and an honest no-results message links to the support form.
- ensures-3: clear simple English, labelled search box, keyboard usable, visible focus,
  44px+ targets, no overflow on mobile/desktop in light/dark.
- invariants-1: no invented answers, articles, AI claim, or product fact (country, carrier,
  price, data, rating, coverage, speed, hotspot, network, validity, activation, fair use);
  dry-run wording stays honest; cookie, compatibility, chatbot and support flows keep working.
- forbidden-1: real order, payment, provisioning or account creation; fake articles or answers;
  listing a route that does not exist; weakening any gate or baseline.
- failure-1: with no script every topic link and the support form stay visible and usable;
  a query with no match shows the honest message, never a guessed answer; rollback is
  reverting this story, which removes the search and leaves /support/ as before.
| requires-1 | test:tests/test_story62_help_search.py::test_markup_accessibility_and_wiring |
| ensures-1 | test:tests/test_story62_help_search.py::test_topics_link_only_to_existing_routes |
| ensures-2 | test:tests/test_story62_help_search.py::test_filter_logic_executed |
| ensures-3 | test:tests/test_story62_help_search.py::test_markup_accessibility_and_wiring |
| invariants-1 | test:tests/test_story62_help_search.py::test_no_invented_claims |
| forbidden-1 | test:tests/test_story62_help_search.py::test_no_invented_claims |
| failure-1 | test:tests/test_story62_help_search.py::test_filter_logic_executed |
QA clause: help-search (qa-uiux/run.mjs), four views mobile/desktop light/dark on /support/:
topics listed, type refund filters, no-match message with support form link, clear restores
and refocuses, count announced, overflow 0, console errors none (existing clause). QA runs
after merge/deploy against test2. Policy defects: none found in this audit, none added;
last verified DEF-025 on main, policy/defects.json untouched.
Repair: first CI run flagged linter-weakened from contract prose wording only; reworded,
no gate, baseline or scanner changed. Evidence: local checks, PR CI, exact-head verdicts, test2 smoke and QA, phone check.
Unknown never PASS.
