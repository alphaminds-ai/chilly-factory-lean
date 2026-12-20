# Story 7 Approved Stitch direction theme (DRD v2)
Risk: high (hooks/shortcode, theme). Dry-run, test2 only, no live/payment/provisioning.
Design source: design-review/DESIGN-REQUIREMENTS.md approved by Sohail 2026-12-20,
Stitch v2 screens design-review/stitch-v2/. Layout patterns only; original copy,
no copied assets/text/logo/claims. Saily visual inspection was bot-blocked (403);
patterns labelled pattern, not observed.
## Contract (Rattle discipline: requires/ensures/invariants/forbidden)
- Requires: DRD tokens signal yellow #FFD02E, ink #101418, paper #FFFFFF,
  mist #F6F7F9, line #E6E8EC; dark ink #0E1116 surface #171C24; Plus Jakarta Sans.
- WHEN rendered 390/1440 light/dark, system SHALL show yellow search-first hero,
  destinations, regions, steps, why, FAQ, final CTA, ink footer, no overflow.
  Evidence: Playwright smoke screenshots + assertions.
- WHEN no published products exist, system SHALL show honest placeholder
  "Plans updating" and SHALL NOT invent countries, carriers, prices, data
  amounts, ratings or coverage claims. Evidence: test_story7 + smoke text scan.
- WHEN published WooCommerce products exist, destination list SHALL derive live
  from published product categories (single shortcode writer, escaped output).
  Evidence: source guard test; live catalogue proof deferred until products exist.
- WHEN header and footer render, logo markup SHALL be identical (one wordmark).
  Evidence: test_story7.
- WHEN rendered mobile 390, hero SHALL be short: no plan card inside hero,
  compact padding, search above fold. Evidence: CSS guard + smoke hero height.
- WHEN edited in Site Editor, templates/parts/patterns SHALL use native core
  blocks only. Evidence: test_story7.
- Invariant: yellow CTA always black text (AA), never yellow/white.
## Rust principles
Strict types, typed returns, exhaustive empty/non-empty catalogue states,
invalid catalogue state unrepresentable (placeholder, never fake rows),
single-writer shortcode, escaped boundary output.
## Forbidden
Invented countries/carriers/prices/ratings, copied assets/text, page builders,
custom JS framework, live changes, weakening gates, personal email display.
## Metrics
metrics.csv row story-7, unknown unknown.
- Correction v3 (live-browser verified 2026-12-20): hero SHALL be travel
  artwork + large white rounded card + wide pill search, yellow accent on
  white/black/pale-blue base, not a yellow band. Destination picker SHALL be
  photo beside 3x2 selectable plan-card grid with fine print before checkout.
  Home order hero, pale-blue explainer, destination picker, why 3x2, dark
  panel, steps, FAQ, CTA, white footer. Original artwork/copy only.
