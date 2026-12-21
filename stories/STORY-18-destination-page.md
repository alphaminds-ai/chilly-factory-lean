# Story 18 destination page (approved by Sohail 2026-12-21, Story 18 only; written rules unchanged)
Risk: standard unless hooks/options/checkout touched, then high automatically.
Staging test2 only. Dry-run: no payment, provisioning, or order.
## Contract (Rattle: requires/ensures/invariants/forbidden)
- Requires: catalogue state complete (published=total>=3000, destinations>=200)
  before destination clauses PASS; importing/unknown = FAIL/unknown, never PASS.
- Ensures: destination (product category) page shows breadcrumb, destination
  name heading, plan rows derived live from published WooCommerce products
  for that destination. Nothing hardcoded: no invented countries, prices,
  data, validity, carriers, ratings, coverage.
- Ensures: each plan row shows data, validity, price from product; fine print
  before checkout: speed/fair-use, hotspot, network, activation where
  supplier data provides them; where silent, page says so plainly.
- Ensures: one plan visibly selected (radio, checked), selection changes
  shown selected price, one clear checkout button, no login wall before
  selection. Dry-run: checkout button disabled, no enabled purchase, no
  payment/provisioning call.
- Ensures: mobile+desktop light+dark, overflow 0, toggle flips+persists,
  tap targets >=48px, console/failed requests recorded.
- Ensures: empty/missing destination shows honest
  "Plans updating — check back shortly", never fake products.
- Invariant: screenshots per view; independent reviewer exact head,
  separate from builder. Frontend Done provisional until Sohail phone check.
- Forbidden: weakening visual baseline/smoke, changing catalogue data to
  pass, credential values, live chilly.red, Version 1, rule amendment.
## Evidence
Red test first, local CI, PR CI, independent verdict exact head, merge,
test2 deploy, Playwright smoke+QA mobile/desktop light/dark, screenshots.
## Metrics
Lead measured; tokens/human unknown unless metered, never invented.
