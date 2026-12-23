# Chilly Frontend Design Reference

This file is the single reference for all Chilly frontend design work.
Every frontend story must follow this file. If a story conflicts with this
file, the story stops and this file is updated first, with evidence.
No agent may invent a second design system in a page, a component, or a
pull request description.

Primary sources, read before writing this file on 2026-12-22:

- WordPress Theme Handbook, Theme Structure:
  https://developer.wordpress.org/themes/core-concepts/theme-structure/
- WordPress Theme Handbook, Global Settings and Styles:
  https://developer.wordpress.org/themes/core-concepts/global-settings-and-styles/
- WordPress Theme Handbook, Template Parts:
  https://developer.wordpress.org/themes/templates/template-parts/
- WooCommerce developer documentation, block theme development:
  https://developer.woocommerce.com/docs/theming/block-theme-development/theming-woo-blocks/

## 1. Native WordPress first

The theme is a native WordPress block theme. Presentation uses native
WordPress capability first, in this order:

1. `theme.json` for global settings, presets, styles, custom templates and
   template part registration.
2. Block templates in `templates/` for page structure.
3. Template parts in `parts/` for header and footer.
4. Block patterns in `patterns/` for reusable sections.
5. Core blocks for layout and content: group, columns, heading, paragraph,
   buttons, navigation, search, site title, query, post title, post content,
   term title, spacer, separator, details where suitable.
6. WooCommerce blocks and WooCommerce block templates where suitable.
7. Semantic token CSS only for what native settings cannot express, such as
   the dark skin variables and card component layout.
8. Custom plugin logic only for proven business gaps. Custom logic never
   carries random styling.

Tailwind is not used. React theme switchers are not used. Page builders are
not used. Hardcoded colours outside the token declarations are forbidden.

Required block theme files, per the Theme Handbook, are `style.css` and
`templates/index.html`. Chilly also requires `theme.json`, header and footer
parts, and the templates and patterns named in this file.

## 2. theme.json rules

- Use schema version 3. Validate the file as JSON in checks. Keep the
  `$schema` pointer to the official schema.
- `settings` defines what the editor offers and the presets. Presets become
  CSS custom properties. A preset alone styles nothing.
- `styles` applies the design: root background and text, elements such as
  button, link and heading, and per-block styles under `styles.blocks`.
- `customTemplates` registers custom templates that exist in `templates/`.
- `templateParts` registers every part in `parts/` with name, title and area.
  Header uses the header area. Footer uses the footer area.
- Remember the hierarchy: WordPress defaults, then theme, then child theme,
  then user configuration saved in the database. A database Global Styles
  override can hide a theme file change. When a theme change appears to do
  nothing, check for a database override before adding more CSS.
- Site Editor edits to templates and parts are saved in the database and
  overrule theme files. Any Site Editor change that must survive must be
  copied back into the theme files in Git in the same story.

## 3. Semantic tokens

One token set controls the whole skin. Components use token names only.

| Token | Meaning |
| --- | --- |
| canvas | Page background behind cards |
| surface | Card and header background |
| surface-soft | Search pill, toggle track, soft panels |
| surface-hover | Card hover background |
| ink | Primary text |
| muted | Secondary text |
| line | Card and control borders |
| accent | Primary action background, signal yellow |
| accent-ink | Text on accent |
| radius-card | Card corner radius |
| radius-control | Pill control radius |
| shadow-card | Card elevation |
| font-sans | Base font family |

Light skin: canvas is pale blue-grey, never plain white, so white surface
cards separate clearly from the background. Dark skin: canvas is deep ink,
surface is visibly lighter, line is visible, and accent stays signal yellow.
Changing the skin means changing token values only. It never means editing
components one by one.

Machine rule: raw colour values may appear only in token declarations in
`theme.json` and `assets/tokens.css`. A check must fail on hex, rgb, rgba,
hsl or hsla values anywhere else in theme CSS.

## 4. Templates

| Template | Purpose |
| --- | --- |
| `templates/front-page.html` | Home: header, hero search pattern, popular destinations pattern, how it works pattern, footer |
| `templates/index.html` | Required fallback template |
| `templates/page.html` | Normal pages: title and content |
| `templates/taxonomy-product_cat.html` | Destination plans: term title and plan picker pattern |
| `templates/archive-product.html` | WooCommerce product catalogue override |
| `templates/single-product.html` | WooCommerce single product override |
| `templates/page-cart.html` | Cart page wrapper around assigned page content |
| `templates/page-checkout.html` | Checkout page wrapper around assigned page content |

WooCommerce supplies default block templates, including single product,
product catalog, products by category, product search results, cart,
checkout and order confirmation. The theme overrides a WooCommerce template
only by placing a file with the same name in `templates/`, and only when the
design needs it.

Cart and checkout rule, from WooCommerce documentation: `page-cart.html`
and `page-checkout.html` render the assigned page content inside the
WooCommerce page content wrapper with store notices. The Cart and Checkout
blocks stay in the assigned page content. Never place the Cart or Checkout
block directly in the template as a replacement for post content.

## 5. Template parts

- `parts/header.html`: one logo plus only Login, Cart, dark/light theme
  toggle, language and currency (Sohail, 2026-12-23). No navigation menu,
  no hamburger, no Get eSIM in the header. No duplicate Cart text and cart
  icon. Phone header wraps to two clean rows so controls never crush.
- `parts/footer.html`: logo and short line, then Shop, Support and Company
  columns. Each link appears once. No duplicate Shop heading. No duplicate
  Support heading. No debug text. No raw product list below the footer.
- Parts contain block markup only. Parts sit directly in `parts/`. Nested
  part folders are not supported.
- WooCommerce mini-cart and checkout header parts may be overridden by files
  with the same name in `parts/` only when a story proves the need.

## 6. Patterns

| Pattern | Rule |
| --- | --- |
| Hero search | One hero card, one clear heading, one short line, one pill search |
| Popular destinations | At most eight deduplicated destination cards, then a Show all destinations button |
| Plan picker | Toggle, then one card per plan, price attached to its own card |
| How it works | Three simple steps, no invented claims |

Patterns are PHP files in `patterns/` with a title and slug header. WordPress
registers them automatically. A pattern is registered by one method only.

## 7. Blocks

Use core blocks first: group for sections and cards, columns for footer and
steps, heading and paragraph for text, buttons for actions, navigation for
the menu, search for destination search, site title for the logo text, query
for lists, and term title for destination names.

Use WooCommerce blocks where they fit: product collection for product lists,
product price inside product templates, mini-cart for the cart drawer, and
store notices on cart and checkout. WooCommerce blocks rely on global styles,
so their colours, fonts and button styles come from `theme.json`, including
per-block styles under `styles.blocks` with the `woocommerce/` namespace.

## 8. Visual rules

These rules come from Sohail's phone screenshots. Each rule is a defect if
broken.

1. Home page shows a few popular destinations only, then a clear Show all
   destinations button. No dense plan grid on home. No raw product list.
2. Destination cards are deduplicated by country. Each card shows flag,
   country name, plan count and least published price. Alignment is even.
   Long names wrap cleanly. Cards separate clearly from the background in
   light mode and dark mode.
3. Plan cards: one card per plan. Plan name, data, validity and price are
   inside the same card. Plan details open inside the same card. Price never
   appears before the next plan. No giant border wraps all plans.
4. The All, Unlimited and Fixed toggle must work by real clicks. Unlimited
   shows unlimited plans. Fixed shows fixed plans. Counts match visible
   plans. An empty result says so plainly.
5. Header is clean on mobile. Logo plus only Login, Cart, dark/light,
   language and currency. No menu, no hamburger, no Get eSIM in header,
   no duplicate Cart, no crushed controls.
6. Footer links appear once. Columns are even. No debug text anywhere.
7. Ask Chilly and Help stack with a gap and never cover prices, plan names
   or checkout actions in a way that blocks reading or tapping. On the
   phone all-destinations list they are hidden so they can never cover a
   destination card; help stays in the footer and on other pages.
8. Adaptive layout: mobile one plan column and one full-width destination
   column with compact rows, one row after the other, card height 56-72px, name font at
   most 17px, no giant horizontal pill cards taking the whole screen
   (Sohail, 2026-12-23 12:42, DEF-086); tablet two plan
   columns, desktop two plan columns and three destination columns (desktop approved by Sohail 2026-12-23; preserve it).
   Destination names never break inside a word. No horizontal overflow.
9. Nothing product-related is hardcoded. Destinations, plans, prices, data,
   validity, speed, fair use, network, hotspot and activation derive from
   published WooCommerce products and categories. Supplier silence says
   "not provided by supplier". Unknown counts say "See plans". No invented
   countries, carriers, prices, ratings, coverage or claims.
10. Fine print is available before checkout on every plan.

## 9. Custom gaps, plugin logic only

Native theme capability cannot do these jobs. They stay in plugins, with
presentation following this file:

- Destination derivation with flags, least price and deduplicated counts.
- Search dropdown with least price, spelling help and keyboard support.
- All, Unlimited and Fixed filtering with truthful counts.
- Days selector for one-day plans and travellers selector, with clear total.
- Cart and checkout dry-run rules. No payment or provisioning in dry-run.
- Email-code login, wallet, ledger, affiliate and reseller dashboards.
- Chatbot answers grounded in website information, consent, ticket hook and
  email hook. No ticketing system is built inside the chatbot plugin.
- Language and currency conversion with stated rate source.
- Supplier catalogue sync. Supplier access is Sohail and Muse only.

Each gap needs its own contract. A gap never justifies random theme CSS.

## 10. Machine enforced Ask, Check, Decide, Save, Pick

Ask: the story contract names the exact visual and functional result, the
pages changed, and the clauses from this file that apply. No contract, no
build.

Check: before merge, all of these must pass on the exact version: unit
tests, PHPStan, secret scan, hardcoded colour ban, theme.json validation,
independent reviewer pass, independent security pass, Playwright command
line screenshots and real clicks on mobile, tablet and desktop, in light
mode and dark mode. Screenshots are inspected by a human-quality visual
pass against section 8. A green count alone is never proof.

Decide: merge only when every check passes on the exact version, under the
green auto-approve rule. Red work goes to bounded repair, then dead-letter,
then discard and rewrite with feedback. The main line keeps moving.

Save: every defect updates policy as code, the defect register, contract
clauses, regression tests and quality markers before the story is called
done. This file is updated when a design rule changes.

Pick: the next ready story is picked only after Save is complete. If the
line is idle and ready work exists, the watchdog starts the next lane in the
same run or raises a defect with the blocker named. Parked money, live,
secret and big-decision work never auto-starts.

Post-merge rule: after merge and test site deploy, the same screenshot and
click checks run again. If they fail, roll back the test site to the backup
tag `theme-backup-2026-12-22-pre-rebuild` first, then repair. Frontend done
also requires Sohail's hard-refresh phone check to match the design.

## 11. Site Builder MCP rule

MCP tools for the native Site Builder may project only native WordPress
capability: read and update theme.json tokens, templates, template parts,
patterns and global styles. Every MCP change goes through Git, contract,
screenshots, clicks, reviewer, security and rollback. An MCP tool never
bypasses this file, and never edits the live site directly.

## Tightened contracts, 2026-12-22 corrections
Source: workspace chilly-native-theme DESIGN.md and
IMPLEMENTATION-NOTES.md, Sohail pasted draft corrections.
- theme.json pins https://schemas.wp.org/wp/6.6/theme.json,
  format version 3, minimum WordPress 6.6, PHP 8.1. WooCommerce
  minimum stays unknown until confirmed from the test site.
- Colour tokens live in settings.color.palette. Shadow tokens
  live in settings.custom as shadowCard and shadowRaised, the
  single shadow home; shadow presets are forbidden unless all
  files change together. Radius tokens live in settings.custom. Style variations are editor presets only;
  visitor dark mode is data-theme on the root element, set
  before first paint, system preference first fallback.
- Contrast: body text at least 4.5 to 1; large text, borders,
  icons and controls at least 3 to 1. Ask Chilly and Help keep
  at least 12 pixel gap and zero overlap with price, actions,
  plan details and footer links. These thresholds need
  Playwright proof; until proven they are named gaps, not Done.
- Mobile header (Sohail, 2026-12-23, supersedes drawer design):
  logo plus only Login, Cart, dark/light, language and currency.
  No navigation menu, no hamburger, no Get eSIM in header.
  QA header-126-no-menu fails if any returns visible.
- Database overrides for templates, parts and global styles
  must be listed before visual regression. Unexpected override
  fails or becomes a defect. Deleting overrides is destructive
  and needs Sohail approval plus backup, never automatic.
- WebMCP is separate from Site Builder MCP, progressive
  enhancement only, document model context in secure contexts,
  never deprecated navigator model context. Read-only tools
  only claim read-only. No automatic submit on checkout, login,
  wallet or support. No auto-purchase, auto-pay or provision.
- Shared static checker: scripts/factory/design_check.py.
  Site Builder MCP tools call this same checker; they do not
  duplicate its rules. Offline checker behaviour never replaces
  pinned official schema validation in CI.
- Artwork exemption: assets/hero.svg is a background artwork
  asset and cannot read CSS variables as an external file. Its
  raw colours are the one named exemption in the checker.
  Every other js and svg file is scanned like css.
