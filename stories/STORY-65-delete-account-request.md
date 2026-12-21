# Story 65 — Delete-account request (issue #93)
Approval: green auto-approve (checks green plus independent reviewer and
security PASS on exact head = policy label, merge, deploy test2; red/FAIL =
repair; money, live, secrets and big decisions still come to Sohail).
Dry-run ON, live chilly.red parked, test2 only. Parked decision items excluded.
Fresh rewrite: Story 64 / PR #92 (self-service delete account) was discarded
unmerged after three security FAILs. An absolute check-then-delete race
guarantee is impossible when external writers do not take the lock.
Feedback to the story writer: do not promise instant self-service deletion;
write it as a request flow, as here. Nothing from PR #92 is reused.
Audit (main c78513a): support tickets already exist. chilly_support_shortcode
renders #chilly-support-form on /support/; chilly_support_ticket (nonce,
honeypot, topic allowlist) stores a private post titled "Support ticket:
{topic}" with the message and a "Contact: {email}" line, rate limited by the
options-row counter chilly_support_rate_{md5(ip|hour)} at 5 per hour, and
redirects with a signed ticket reference. Email-code login creates exactly
customer, chilly_reseller or chilly_affiliate. My Account is WooCommerce
/my-account/; logged out it shows the login form. No existing policy states a
deletion time, so none is promised. This story reuses that ticket storage;
there is no second ticket system.
Risk: high (auth, roles, personal data, storage write). Security verdict on
exact head required. No deletion happens in this story.
- requires-1: a logged-in user whose roles are a non-empty subset of
  customer, chilly_reseller and chilly_affiliate sees a delete-account
  request section in My Account (woocommerce_account_dashboard) saying in
  plain English that the account is not deleted instantly, support verifies
  identity, records, wallet and orders, then deletes the account or explains
  what blocks it, and support will reply. No time or SLA is promised.
- requires-2: an administrator or any user with manage_options, and any
  logged-in user whose roles are not that subset, sees a contact-support
  message with a link to /support/ and no request form. Logged-out visitors
  see no section and no form.
- ensures-1: sending a request needs POST to admin-post.php, a valid nonce,
  the checkbox ticked with exact value 1, and the typed confirmation exactly
  DELETE REQUEST as raw input (strict comparison, no trimming, no case
  folding, no sanitising that could turn a near miss into a match).
- ensures-2: the request is for the current account only. No user id or
  email is read from input; the email and user id come from the current user
  on the server. A valid request creates one private support ticket in the
  existing storage, titled as a support ticket, category delete-account in
  post meta and in the ticket text, status pending, with user id and contact
  email in the ticket only, as existing support tickets carry the contact
  email.
- ensures-3: a duplicate pending request is blocked and idempotent. An
  atomic INSERT IGNORE claim row per user id is taken before the ticket is
  created; a second request, including a concurrent one, creates no second
  ticket and shows the honest already-requested message, which also covers
  the section on later visits instead of the form.
- ensures-4: the existing support rate counter is reused (same
  chilly_support_rate_ hour bucket, 5 per hour per IP, shared with the
  support form). Over the limit, nothing is created.
- invariants-1: no account is deleted, no session is destroyed, no wallet,
  ledger or order is changed, and no user meta is written. The only writes
  are the claim row, the private ticket post and its meta.
- invariants-2: personal data minimum. User id and email appear only inside
  the private ticket and its meta; never in a URL, redirect, log line or
  page marker. Redirects carry only a fixed state word.
- failure-1: fail closed. Off the test2 host, bad nonce, non-POST, wrong
  confirmation, unticked checkbox, rate limit, or unknown or failed storage
  (claim query error, ticket insert error) creates nothing and claims no
  success; a failed ticket insert releases only its own claim token. If a
  claim exists but its ticket cannot be shown, the user is told a request is
  already recorded and to contact support, never that deletion happened.
  Rollback is reverting this story; tickets already created stay as ordinary
  private support tickets for support to handle.
- forbidden-1: instant or self-service deletion, promising a deletion time,
  deleting or logging out the user, touching wallet or orders, accepting a
  target user or email from input, a second ticket system, real deletion or
  account creation in QA, secrets, live changes.
| requires-1 | test:tests/test_story65_delete_account_request.py::test_render_roles_and_wording |
| requires-2 | test:tests/test_story65_delete_account_request.py::test_decision_roles_admin_logged_out |
| ensures-1 | test:tests/test_story65_delete_account_request.py::test_decision_exact_confirm |
| ensures-2 | test:tests/test_story65_delete_account_request.py::test_handler_own_account_ticket_storage |
| ensures-3 | test:tests/test_story65_delete_account_request.py::test_duplicate_claim_idempotent |
| ensures-4 | test:tests/test_story65_delete_account_request.py::test_rate_limit_and_fail_closed |
| invariants-1 | test:tests/test_story65_delete_account_request.py::test_no_deletion_or_side_effects |
| invariants-2 | test:tests/test_story65_delete_account_request.py::test_no_deletion_or_side_effects |
| failure-1 | test:tests/test_story65_delete_account_request.py::test_rate_limit_and_fail_closed |
| forbidden-1 | test:tests/test_story65_delete_account_request.py::test_render_roles_and_wording |
QA clause: delete-request-logged-out (qa-uiux/run.mjs), four views
mobile/desktop light/dark: /my-account/ logged out shows the login form, no
delete-request section, form or confirmation input is present, overflow 0,
theme matches, console errors none (existing clause). QA never submits with
a real account and creates no account; the logged-in form markers
(data-delete-request, delete_confirm, delete_understand) are asserted in the
unit tests. QA runs after merge/deploy against test2.
Policy defects: none found in this audit, none added. Verified on main
c78513a that policy/defects.json ends at DEF-025; DEF-026 existed only in
discarded PR #92 and is not on main, so no DEF entry is added here.
Evidence: local checks, PR CI, exact-head verdicts, test2 smoke and QA,
phone check. Unknown never PASS.
