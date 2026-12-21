# Story 20 email-code + social login, reseller/affiliate/wallet dashboard
Approved batch: Sohail 2026-12-21. Risk high: auth/roles/options/meta.
Test2 only. Dry-run: no payment/provisioning/payout.
## Contract
- Ensures: one Login/Register card, passwordless email code, auto-register
  customer/reseller/affiliate only, never administrator; admin wp-login intact.
- Ensures: code hashed at rest, 10-minute expiry, single use, attempt cap,
  per-email/IP rate limit, nonce, generic response (no account enumeration),
  code never logged/rendered; mail failure stated honestly.
- Ensures: social login buttons for customers/resellers/affiliates shown as
  coming soon disabled until Sohail supplies provider credentials; no
  Passkey/Apple/WhatsApp; crashed Social Login plugin never re-enabled.
- Ensures: reseller/affiliate roles frontend only, wp-admin blocked (ajax
  excepted), supplier access never granted, own records only.
- Ensures: dashboard shows own wallet balance/ledger from chilly tables,
  affiliate link + 10% commission/30-day attribution terms, reseller markup
  percent validated server-side, checkout dry-run disabled, no payout claim.
- Ensures: ref attribution cookie 30 days, sanitized, existing affiliate only,
  self-referral rejected.
- Forbidden: credentials in code/chat/logs, live, Version 1, real money.
## Evidence
Red test, local CI, PR CI, independent reviewer+security exact head,
policy-approved, merge, deploy smoke, QA mobile/desktop light/dark.
