# Story 54 — Days selector for one-day plans + Unlimited/Fixed data toggle

Approval: Sohail 2026-12-21 15:06 Asia/Dubai approved a quantity/days
selector for unlimited one-day plans; follow-up same day: add an
Unlimited and Fixed data toggle on destination plans with a clear
filter derived from the live catalogue. Catalogue truth checked first:
1,434 of 3,288 published supplier packages are 1-day (per-day) plans;
only 8 packages carry "Unlimited" in the supplier name (Japan,
3-15 days, volume sentinel about 999 GB). So eligibility and type are
derived from published product facts, never invented: one-day means
validity meta is exactly "1 day"; unlimited means the published plan
name says Unlimited; everything else is fixed data.

## Contract (Rattle discipline)
Requires: published WooCommerce products on test2 with price, validity
and data meta derived from the supplier catalogue; dry-run ON.
Ensures:
1. Destination page shows a clear segmented toggle: All plans /
   Unlimited data / Fixed data, each with its live count for that
   destination. Choosing Unlimited shows only unlimited plans;
   choosing Fixed shows only fixed-data plans; All restores every
   plan. A type with zero plans is shown with count 0 and choosing it
   shows an honest "no such plans for this destination" message,
   never fake rows. If filtering hides the selected plan, the first
   visible plan becomes selected and the shown price follows it.
2. When the selected plan is a one-day plan, a days selector appears:
   minus button, number of days (1 to 30), plus button, all at least
   44px tap targets, keyboard accessible with clear labels. One-day
   plan rows show the price as per day.
3. The price is always clear: breakdown reads unit price x N days =
   total, and the selected-plan price shows the total. Changing days
   or plan updates both immediately. Currency choice converts the
   total and breakdown from the USD base, same as other prices.
4. Multi-day fixed plans get no days selector; their shown price is
   the plan price. Nothing is hardcoded: counts, eligibility, type
   and prices derive live from published products.
5. Mobile/desktop x light/dark Playwright QA selects a one-day plan,
   increases and decreases days, asserts breakdown and total maths,
   switches Unlimited/Fixed/All and asserts only matching rows are
   visible with correct counts, and asserts no overflow.
Forbidden: hardcoded destinations, prices, counts or plan types;
presenting a fixed plan as unlimited; dummy toggle/selector;
weakening gates; live deploy; payment or provisioning (dry-run:
checkout stays disabled, no order is created).
Failure: no one-day plan selected -> selector hidden, price is plan
price; invalid days input -> clamped to 1-30, never a wrong total;
unknown plan type -> treated as fixed only when the name does not say
Unlimited, and counts still add up to All.
Evidence: red test first, local CI, QA clauses
days-selector-total + data-type-toggle, screenshots, smoke.
Risk: high (price display, policy register) — independent reviewer +
security verdicts and Sohail policy approval bound to exact head
before merge; frontend Done provisional until Sohail phone check.
Policy: DEF-016 one-day plans had no days quantity or clear total;
DEF-017 destination plans had no Unlimited/Fixed filter. Both get
contract clause, regression test and QA marker in this cycle.

## Added same day: clear cart and checkout, dry-run only
Sohail follow-up: cart/checkout missing. Ensures, in addition:
6. Destination page has a clear "Add to cart" button for the selected
   plan and chosen days, and the header has a Cart link with item
   count on every page. Adding stores only a dry-run cart in the
   browser; no WooCommerce order, payment or provisioning happens,
   and products stay not purchasable.
7. Cart page clearly lists each item: plan, destination, unit price,
   days, line total, remove button, clear-cart button, grand total,
   and a "Go to checkout" link. Empty cart says so plainly and links
   back to destinations.
8. Checkout page clearly shows the same order summary and total, with
   payment plainly disabled in dry-run: "Pay (dry-run disabled)"
   button cannot be clicked, and text states no payment is taken, no
   eSIM is provisioned and no order is created.
9. QA adds the selected one-day plan with chosen days to cart, asserts
   cart item and total maths, checkout summary and disabled pay, then
   clears the cart, on mobile/desktop x light/dark.
Policy: DEF-018 cart/checkout path missing for selected plans.
