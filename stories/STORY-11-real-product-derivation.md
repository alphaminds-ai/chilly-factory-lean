# Story 11 Real product derivation
Risk: high (hooks, post type). Dry-run, test2 only.
## Contract (Rattle requires/ensures/invariants/forbidden)
- WHEN WooCommerce absent, plugin SHALL register native product post
  type + product_cat taxonomy (Woo registration wins when present).
- WHEN published products exist, destinations/plans SHALL derive live
  from them: title, price+currency meta, speed/fair-use, hotspot,
  network, validity meta rendered only when present, all escaped.
- WHEN catalogue empty, honest placeholder SHALL render; invented
  destination/price/carrier state is unrepresentable.
- Staging proof product SHALL be clearly labelled test, seeded once
  on test2, smoke SHALL assert derived card + destination render.
## Forbidden
Invented commercial claims, copied assets, live catalogue changes.
## Metrics
metrics.csv row story-11, unknown stays unknown.
