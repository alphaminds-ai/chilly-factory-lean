# Story 16 eSIMAccess catalogue -> WooCommerce products (test2)
Risk: high (hooks, post/meta writes, external API, money prices).
Staging test2 only. Dry-run provisioning: no order/payment/provisioning
call exists in this path. Live parked, Version 1 paused.
Source: eSIMAccess API documentation (docs.esimaccess.com):
POST /api/v1/open/package/list, HMAC-SHA256 signed headers
RT-AccessCode/RT-Timestamp/RT-RequestID/RT-Signature, data in bytes,
price/retailPrice in 1/10000 currency units. Packages fetched for the
staging seed through the WordPress MCP plugin ability
chilly/esimaccess-tool (tool=packages) on the existing site; no
credential value read, printed or stored. Nothing hardcoded: no
destination, price, carrier, speed or plan list in code.
## Contract (Rattle discipline: requires/ensures/invariants/forbidden)
- Requires: supplier rows validate by type (packageCode, slug, name,
  locationCode, positive volume/duration/retailPrice, 3-letter
  currency); invalid or duplicate packageCode rows SHALL be rejected.
- Ensures: valid packages SHALL upsert as WooCommerce products
  (WC_Product_Simple when WooCommerce active; native product post type
  fallback only until WooCommerce installs on test2), SKU=packageCode,
  category derived from supplier location, regular price derived from
  retailPrice, draft first then published on staging only, idempotent
  re-run creates 0 duplicates. ALL supplier packages SHALL load (Sohail 2026-12-20: load all
  eSIMAccess catalogue via MCP into WooCommerce); no per-destination cap.
  Catalogue visibility visible; purchasable filter enforces dry-run.
- Ensures: fine print meta derives only from supplier fields: data,
  validity, speed, network operators, fair-use policy. Absent field =
  absent claim, never invented.
- Ensures: frontend destinations/plans derive live from published
  products/categories/prices/fine print; staging test product SHALL NOT
  render once real catalogue exists.
- Invariant: credentials by name only (ESIMACCESS_ACCESS_CODE,
  ESIMACCESS_SECRET_KEY constants); when present, sync SHALL fetch
  signed package/list server-side; secret never in code/logs/frontend.
- Invariant: batched import with persisted progress; partial import
  never claims complete; marker reports published/categories/source/
  state, unknown renders fail values.
- Forbidden: hardcoded catalogue data, publishing on live, supplier
  order/provisioning/payment calls, credential values anywhere,
  weakening visual baseline or smoke to pass.
## Evidence
Red test first; local CI + PHPStan; PR CI; independent reviewer +
security exact-head verdicts; merge; serialized test2 deploy; Playwright
smoke mobile/desktop light/dark + visual gate asserting real catalogue
marker, destination list and priced plan cards.
## Metrics
metrics.csv story-16 row; lead measured, tokens/human unknown unless metered.
