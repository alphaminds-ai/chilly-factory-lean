# Story 61 — Travellers quantity (issue #85)
Approval: Sohail approved proceeding with ready no-decision items without asking; green auto-approve
(checks green plus independent reviewer and security PASS on exact head = policy label, merge,
deploy test2; red/FAIL = repair/dead-letter; money, live, secrets, big decisions still come to him).
Dry-run ON, live parked, test2 only. Audit (main d6b6106): no travellers/quantity code exists; total
is unit x days only. Fixed plans store days multiplier 1 (unit covers published validity in fine
print) yet cart maths prints "x 1 day", inventing validity (DEF-024).
Risk: standard (browser-only dry-run cart maths/display; no money/auth/SQL/hooks/meta).
- requires-1: travellers is a whole number from 1 to 10, default 1; typed, stored or legacy values
  outside that range, missing or unreadable become the nearest bound or 1, never zero, negative,
  fractional or unbounded.
- ensures-1: every destination plan form shows a Travellers selector with minus and plus buttons and
  a number input, clear accessible labels and 44px targets, usable and without overflow on mobile
  and desktop, light and dark.
- ensures-2: before Add to cart the selected total equals unit price x days x travellers and the
  breakdown says so in plain words; one-day plans keep the /day price and 1-30 days selector, fixed
  plans keep multiplier 1 for their published validity and travellers still multiply.
- ensures-3: Add to cart stores travellers with the item; cart line maths, line total, grand total
  and the cart badge count travellers; quantity is editable in the cart within 1-10 and remove and
  clear still work; checkout summary shows travellers, days for one-day plans or validity fine print
  for fixed plans, and the same total; Pay stays dry-run disabled.
- ensures-4: a legacy cart item with no travellers counts and is labelled as 1 traveller; a new
  fixed-plan item makes no day claim in cart maths (DEF-024), its validity stays in the fine print
  repeated in cart and checkout.
- invariants-1: no product fact is invented or hardcoded; unit price, title, destination and fine
  print still derive live from the published WooCommerce plan; fine print, cookie consent, pretty
  slugs, search, Unlimited/Fixed toggle and currency re-render keep working.
- forbidden-1: real order, payment or provisioning; quantity above 10 or below 1; hiding the total
  change until cart; weakening any gate or baseline.
- failure-1: script absent or storage blocked leaves plan rows, prices and fine print readable and
  takes no payment; a bad stored quantity is clamped on read; rollback is reverting this story, and
  stored travellers is then ignored safely.
| requires-1 | test:tests/test_story61_travellers_quantity.py::test_clamp_and_total_math |
| ensures-1 | test:tests/test_story61_travellers_quantity.py::test_selector_markup_and_targets |
| ensures-2 | test:tests/test_story61_travellers_quantity.py::test_clamp_and_total_math |
| ensures-3 | test:tests/test_story61_travellers_quantity.py::test_cart_checkout_wiring |
| ensures-4 | test:tests/test_story61_travellers_quantity.py::test_legacy_and_fixed_honesty |
| invariants-1 | test:tests/test_story61_travellers_quantity.py::test_cart_checkout_wiring |
| forbidden-1 | test:tests/test_story61_travellers_quantity.py::test_cart_checkout_wiring |
| failure-1 | test:tests/test_story61_travellers_quantity.py::test_legacy_and_fixed_honesty |
QA clause: travellers-quantity + travellers-legacy-cart (qa-uiux/run.mjs), mobile/desktop
light/dark: bounds, total change, stored travellers, cart edit/totals, checkout, Pay disabled,
legacy 1 traveller, no overflow. Repair (DEF-025): Story 54 test asserts the shared stepper
bounds/clamp contract instead of the removed Math.min(30 literal, and QA cookie-consent
distinguishes missing chillyConsent from a correct null choice.
Evidence: red tests, local checks, PR CI, exact-head verdicts,
test2 smoke and QA, phone check. Unknown never PASS.
