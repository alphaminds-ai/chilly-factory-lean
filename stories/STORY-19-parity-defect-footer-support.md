# Story 19 parity defect + footer/support/legal/SEO/chatbot
Approved batch: Sohail 2026-12-21 "Get on to work" feature parity Version One.
Risk high: hooks/options. Test2 only. Dry-run. Auto-approve OFF.
## Contract
- Requires: catalogue complete before parity clauses PASS; unknown never PASS.
- Defect: QA run 50727167266, WooCommerce coming-soon intercepts anonymous
  shop/product/destination/search/cart/checkout (48 FAIL) while home renders.
- Ensures: on test2 host only, coming-soon/store-pages-only options forced off;
  anonymous shop/product/destination/cart/checkout render real content, never
  "Great things are on the horizon" coming-soon page.
- Ensures: policy-as-code defect register: every defect has id, clause,
  regression test, smoke/QA marker; policy gate fails missing mapping.
- Ensures: footer menu columns Shop/Support/Company/Partner with destinations,
  shop, help centre, support, privacy, terms, refund, account links (partner/affiliate/login/wallet
  added Story 20); one logo; no personal email; mobile/desktop light/dark.
- Ensures: support/help/privacy/terms/refund pages created idempotently on
  test2, existing edited pages never overwritten; support form nonce+honeypot,
  private ticket, no email-sent claim, no order/QR/ICCID data.
- Ensures: guided help chatbot widget, labelled not AI, deterministic answers
  grounded in catalogue/support/legal links, no order data, closes, keyboard
  accessible, does not cover checkout controls, overflow 0.
- Ensures: SEO meta description/canonical/OpenGraph derived from page/product;
  staging noindex invariant preserved; no invented claims/company facts.
- Forbidden: live, Version 1, payment/provisioning, provider/AI keys, weakening
  gates/baseline, hardcoded catalogue facts, personal email display.
## Evidence
Red test, local CI, PR CI, independent reviewer+security exact head,
policy-approved (Sohail batch), merge, test2 deploy smoke, QA functional.
Frontend Done provisional until Sohail phone check.
