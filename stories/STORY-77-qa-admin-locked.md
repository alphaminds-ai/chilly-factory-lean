# Story 77 — QA admin locked clause bot challenge repair (issue #117, DEF-038)
Risk: high
Approval: builder does not merge or apply the policy label; green
auto-approve stays with the coordinator lane after independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Builder does not deploy while QA is running; pull request only.
Audit (main 7f68e4e, QA run 50896140964): TOTAL 292 PASS 280
FAIL 12, and every failure is support-ops-locked plus
console-errors plus failed-requests in desktop-light,
desktop-dark, mobile-light and mobile-dark. The Story 75 clause
navigates the browser to the wp-admin support inbox URL, which
redirects anonymous visitors to wp-login, where the host human
challenge intercepts the page, so the login text is absent, the
challenge scripts error in the console and a challenge request
fails with 401. No inbox marker, resolve input, ticket title or
contact line leaked in any view; the product lock held and the
QA clause itself is the defect. DEF-038 records it, next free
after DEF-037 taken by the open backup readiness pull request
116. Helper-only: one fetch helper in the QA runner plus the
clause rewrite, no product code, no new route and no whitelist.
- requires-1: the support-ops-locked clause in all 4 views fetches the wp-admin support inbox URL as a logged-out request with redirects off, never browser-navigating to wp-admin or wp-login, and passes only on a redirect to the same-origin /wp-login.php path (a bare 403 or a 200 never passes), with no inbox marker, resolve input, ticket title or contact line in the response body.
- requires-2: the same adminLockedFetch and adminLocked helper is the pattern for every future admin locked clause, including backup readiness from pull request 116 when it lands, and a regression test fails if any QA clause browser-navigates to wp-admin again.
- ensures-1: the host human challenge page is never loaded by the clause, so it creates no console error and no failed request, and console-errors and failed-requests keep asserting zero with no whitelist, exception or filtering of challenge records.
- ensures-2: a bare 403 or a 200 answer never passes the clause, whether it is a challenge page or a leaked admin page, and transient 429 or 5xx answers retry bounded like navigation while assertion failures never retry, so unknown stays unknown and never PASS.
- invariants-1: test2 only, dry-run ON, live parked, unknown never PASS, no secret values in code, logs or records, skipped deploy is not Done; the clause never logs in, resolves, creates a ticket or sends a POST, and clause count per view is unchanged.
- failure-1: if WordPress stops redirecting anonymous admin requests to wp-login, or any inbox data appears in the body, the clause fails by name in every view instead of passing on challenge text; rollback is reverting this story, which restores the navigating clause and its known challenge failures, with no product or data change to undo.
- forbidden-1: whitelisting or filtering console or failed-request records, accepting a challenge page as proof of lock, weakening the no-inbox-data markers, logging in from QA, product changes to work around the host challenge, secrets, live changes, builder self-labelling or merging.
| requires-1 | test:tests/test_story77_qa_admin_locked.py::test_support_clause_fetches_never_navigates |
| requires-2 | test:tests/test_story77_qa_admin_locked.py::test_no_qa_clause_navigates_to_wp_admin |
| ensures-1 | test:tests/test_story77_qa_admin_locked.py::test_console_and_failed_requests_no_whitelist |
| ensures-2 | test:tests/test_story77_qa_admin_locked.py::test_helper_redirect_to_same_origin_login_only |
| invariants-1 | test:tests/test_story77_qa_admin_locked.py::test_contract_and_defect |
| failure-1 | test:tests/test_story77_qa_admin_locked.py::test_helper_redirect_to_same_origin_login_only |
| forbidden-1 | test:tests/test_story77_qa_admin_locked.py::test_console_and_failed_requests_no_whitelist |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 77.
Story ask: does Story 77 make the support-ops-locked QA clause prove the admin lock truthfully by fetch, redirect to the same-origin /wp-login.php path only (bare 403 and 200 never pass) with no inbox data, without loading the host human challenge or whitelisting its console errors, at the exact head?
- ASK: each gate names its question, who is asked, Story 77, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-038 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
QA clause: support-ops-locked in all 4 views fetches the support
inbox admin URL with redirects off and requires a redirect to
the same-origin /wp-login.php path only (a bare 403 or 200 never
passes), no data-support-ops marker, no ticket_id
resolve input and no ticket or contact line in the body;
console-errors and failed-requests stay zero with no whitelist.
The clause never navigates to wp-admin, never logs in and never
resolves. Unknown never PASS.
