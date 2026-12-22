# Chilly Vanilla

Clean native WordPress block theme, started from scratch on
2026-12-22 at Sohail's direction. The old `chilly-lean` theme is
parked: its files stay in the repository for rollback, but it is
no longer deployed or activated on test2.

- `theme.json` version 3: semantic palette, typography, spacing,
  settings.custom shadowCard/shadowRaised tokens, custom templates, template parts.
- `assets/tokens.css`: the one CSS file allowed raw colour values,
  light and dark skins. `assets/components.css` uses tokens only.
- `templates/`: front page, index, page, destination plans
  (`taxonomy-product_cat`), product catalogue, single product,
  cart, checkout, 404.
- `parts/`: one header, one footer. No duplicate entries.
- `patterns/`: hero search, popular destinations, plan picker,
  how it works.
- Business logic stays in plugins. Destination derivation, plan
  cards, search, login, wallet, chatbot and checkout dry-run are
  plugin shortcodes and data. The purchase flow (days and
  travellers selectors, selected price, add to cart, view cart,
  cart and checkout panels, checkout button disabled in dry-run
  is the plugin gap on destination and single-product pages.
  Nothing product-related is hardcoded in this theme, and no
  template, part or pattern uses the raw HTML block.

Test2 only. Dry-run on. Live parked.

## Rollback

Redeploy the backup tag `theme-backup-2026-12-22-pre-rebuild` to
test2 only, or revert the Story 116 pull request. Reverting
restores the old activation (`chilly-lean`), the old deploy list
and the old smoke marker in one move. Then smoke must pass again
before anyone calls the rollback done.
