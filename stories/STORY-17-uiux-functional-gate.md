# Story 17 UI/UX functional gate (test2 catalogue)
Risk: standard (QA script + evidence; any theme/plugin fix re-routes by
its own risk). Staging test2 only. Dry-run: no payment/provisioning,
no real account creation with personal data, no order placement.
## Contract (Rattle: requires/ensures/invariants/forbidden)
- Requires: catalogue state complete (published=total>=3000,
  destinations>=200) before catalogue clauses can PASS; importing or
  unknown = FAIL/unknown, never PASS.
- Ensures: home renders hero, pill search, destination list (>=50),
  priced plan cards (>=3) with fine print, no invented claims, no
  horizontal overflow, mobile+desktop light+dark, toggle flips and
  persists.
- Ensures: search for a real destination returns matching products;
  destination/category page lists priced plans; product page shows
  price, fine print, dry-run not-purchasable state (no fake buy).
- Ensures: plan selection state is visible/selectable where offered;
  checkout/cart/account routes render without fatal/500, account
  shows login form, checkout dry-run marker reconciles, no payment
  gateway or provisioning call is made by the test.
- Invariant: screenshots per view/flow saved as evidence; console
  errors and failed requests recorded, not hidden.
- Forbidden: hardcoded catalogue expectations beyond contract floors,
  weakening visual baseline/smoke, creating real orders/accounts,
  credential values anywhere.
## Evidence
Playwright script qa-uiux/run.mjs, results.json, screenshots,
report.md clause table. Defects found -> fix in lean repo through
contract/CI/verdict/deploy/smoke, or report exact blocker.
## Metrics
Lead measured; tokens/human unknown unless metered.
