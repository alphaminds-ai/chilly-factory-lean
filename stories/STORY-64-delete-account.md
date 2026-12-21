# Story 64 — Delete account self-service (issue #91)
Approval: Sohail approved proceeding with ready no-decision items without asking;
green auto-approve (checks green plus independent reviewer and security PASS on exact
head = policy label, merge, deploy test2; red/FAIL = repair; money, live, secrets and
big decisions still come to him). Dry-run ON, live chilly.red parked, test2 only.
Audit (main c78513a): no account self-deletion exists; no wp_delete_user or
delete-account code in the plugin or theme. Existing account area is the dashboard
shortcode on /wallet/, /partner/ and /affiliate/ plus WooCommerce My Account.
Storage audited: chilly_wallets.balance_cents, chilly_orders, chilly_ledger,
WooCommerce orders, chilly_markup_percent user meta, authored posts.
Risk: high (auth and account deletion; security verdict required).
- requires-1: logged-in customer, reseller or affiliate only, in the existing
  dashboard and My Account area; administrator, super-admin and any user with
  manage_options can never delete themselves here and see contact support instead.
  Roles must be a non-empty subset of customer/reseller/affiliate exactly: any
  extra role (editor, shop_manager, subscriber, administrator, ...) blocks with
  contact support in both the section and the handler (DEF-027).
- ensures-1: two-step confirm, type DELETE exactly plus an understanding checkbox,
  nonce, POST only, server-side auth and role checks; only the current user's own
  account can be deleted and any user_id input is ignored, never read.
- ensures-2: honest re-auth: the current email-code session is the sign-in, so no
  password check is invented or asked for, and the page says so plainly.
- ensures-3: before deletion, plain warnings cover wallet balance and ledger,
  orders, and affiliate and reseller records; a non-zero wallet balance or any
  active record above blocks deletion with a contact-support message, and unknown
  storage state fails closed as unknown, never deletes. No payment or payout runs.
  WooCommerce unavailable (wc_get_orders missing, error or exception) is unknown,
  never zero orders; Woo orders are queried by customer_id and billing_email with
  status all (any excludes checkout-draft/trash). Guest comments under the same
  email and authored posts in every status including trash also block (DEF-027).
- ensures-4: on success the user is deleted with WordPress native wp_delete_user
  with no reassignment, auth cookies and session and the chilly_ref affiliate
  cookie are cleared, and the browser redirects home with a plain deleted message;
  no personal data appears in logs or URLs.
- invariants-1: dry-run and test2 host gate stay; live is untouched; frontend-only
  roles still never reach wp-admin except the nonce-checked admin-post handler.
- forbidden-1: deleting another user, admin self-deletion here, GET deletion,
  password invention, payment, payout, provisioning, creating or deleting real
  accounts in QA, using Sohail's account, weakening any gate or baseline.
- failure-1: wrong confirm, missing checkbox, blocked or unknown records, and a
  failed wp_delete_user all leave the account in place with a plain message;
  rollback is reverting this story, which removes the section and handler only.
- ensures-5 (DEF-027 race guard): deletion holds per-user and per-email MySQL
  GET_LOCK (2 second timeout, fail closed if not acquired, RELEASE_LOCK in
  finally) through tombstone, recheck, wp_delete_user and wallet cleanup. Inside
  the locks the account is tombstoned first (block-login meta the email-code
  request/verify handlers check under the same email lock, every role removed,
  pending code deleted, all sessions destroyed), records are re-checked after
  tombstone immediately before deletion, the wallet row is removed only by a
  conditional zero-balance delete, and a post-delete sweep reports cleanup
  instead of success if any record remains. A failed or blocked deletion after
  tombstone restores roles and removes the tombstone meta.
- residual-1 (honest, not a PASS claim): external writers that do not take these
  locks (WooCommerce checkout, core comment/post inserts, a direct wallet
  credit) can still write during deletion. The tombstone, role removal and
  session destruction stop new authenticated activity from this account first,
  and the sweep detects a late record and fails loudly, but an absolute
  no-concurrent-record guarantee is impossible in this architecture without
  every writer taking the lock or a contract amendment accepting the residual.
| requires-1 | test:tests/test_story64_delete_account.py::test_admin_and_role_blocked |
| ensures-1 | test:tests/test_story64_delete_account.py::test_confirm_and_own_account_only |
| ensures-2 | test:tests/test_story64_delete_account.py::test_confirm_and_own_account_only |
| ensures-3 | test:tests/test_story64_delete_account.py::test_records_block_fail_closed |
| ensures-4 | test:tests/test_story64_delete_account.py::test_success_path_wiring |
| invariants-1 | test:tests/test_story64_delete_account.py::test_success_path_wiring |
| forbidden-1 | test:tests/test_story64_delete_account.py::test_confirm_and_own_account_only |
| failure-1 | test:tests/test_story64_delete_account.py::test_records_block_fail_closed |
QA clause: delete-account (qa-uiux/run.mjs), four views mobile/desktop light/dark:
logged-out /wallet/ and /my-account/ show login and no delete form, overflow 0,
theme matches, console errors none (existing clause). QA creates and deletes no
real account and never uses Sohail's account. Repair (reviewer/security FAIL 139d995): DEF-026 added after DEF-025;
raw unsanitized confirm, comments and guest billing-email orders block,
pending email code and all sessions destroyed, fresh record re-check
immediately before deletion, zero wallet row and consent cookie cleared.
Repair round 2 (reviewer 7919063790, security 7919067704): DEF-027 added after
DEF-026 (main max DEF-025 verified); dual-role subset, Woo-absent unknown with
status all, guest-email comments, trashed posts, GET_LOCK plus tombstone plus
conditional wallet delete plus post-delete sweep, email-code lock/tombstone.
Evidence: local checks, PR CI, exact-head verdicts, test2 smoke and QA, phone check.
Unknown never PASS.
