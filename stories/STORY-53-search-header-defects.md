# Story 53 — Search, header alignment, language and currency defects

Approval: Sohail defect report 2026-12-21 14:03 Asia/Dubai (search not
working, mobile Get eSIM misaligned, language/currency missing, no search
dropdown with least country plan price). Escape audit: Story 17 QA only
asserted a search input exists and a direct search URL returns links; it
never typed in the hero search, never checked a dropdown, least price,
language, currency, or Get eSIM alignment. Those clauses are added here
and to QA in the same cycle (policy-as-code).

## Contract (Rattle discipline)
Requires: published WooCommerce products/categories on test2; dry-run ON.
Ensures:
1. Typing/focusing hero (and CTA) search opens a dropdown (listbox) of
   matching destinations derived live from published product categories,
   each row showing destination, plan count, and least published plan
   price ("from USD x.xx"); selecting navigates to that destination.
2. Submitting search (JS or no-JS) resolves an exact/partial destination
   to its category page; otherwise product search results. Never a dead
   post search, never invented destinations/prices.
3. Header on every page shows language and currency selectors beside the
   theme toggle and Get eSIM. Currency choice persists (localStorage),
   converts displayed plan/dropdown prices from USD base with the stated
   indicative rate source shown in the selector title; language choice
   persists, sets html lang/dir, and translates header/hero/search chrome.
4. Mobile header: Get eSIM button fully visible, vertically centred with
   logo/toggle, no overlap/overflow at 360-430px; selectors on their own
   aligned row. Desktop single aligned row.
5. Mobile/desktop x light/dark Playwright QA types "Japan", asserts
   dropdown visible with least price, clicks through, switches currency
   and language and asserts effect + persistence after reload, asserts
   Get eSIM bounding box inside viewport and centred vs header.
Forbidden: hardcoded destinations/prices/rates presented as live;
dummy selectors; weakening gates; live deploy; payment/provisioning.
Failure: empty catalogue -> dropdown says plans updating, no fake rows;
unknown currency/language -> USD/English default, never PASS on unknown.
Evidence: red test first, local CI, QA clauses, screenshots, smoke.
Risk: high (hooks/redirect, header) — security verdict + Sohail policy
approval bound to exact head before merge; frontend Done provisional
until Sohail phone check.
