# Story 67 — SEO structured data (issue #97, DEF-027)
Approval: green auto-approve (checks green plus independent reviewer and
security PASS on exact head = policy label, merge, deploy test2; red/FAIL =
repair; money, live, secrets and big decisions still come to Sohail).
Dry-run ON, live chilly.red parked, test2 only, staging noindex unchanged.
Parked decision items excluded. The DEF register lives in policy/, so
this PR carries the policy-approved label for the sabotage gate; merge
still needs independent reviewer and security PASS on the exact head.
Audit (main b930b47): Story 19 derived SEO meta/canonical/OG exists, but
there is no JSON-LD anywhere in the plugin, theme, tests or QA. The only
structured data that can appear is WooCommerce native markup: a Product
node on single product pages whose availability maps stock status to
InStock, even though the dry-run filter makes every supplier product not
purchasable. That InStock claim is false on a dry-run store (DEF-027,
next after DEF-026 verified on main). Destination pages use the custom
shortcode, not the Woo loop, so they carry no Product, BreadcrumbList or
ItemList; the home page is not the shop page, so Woo emits no WebSite
there, and nothing emits Organization.
- requires-1: Product/Offer is derived live from the published
  WooCommerce product: name and permalink from the product, price from
  get_price, currency proven USD from _chilly_currency (falling back to
  the store currency) or the Offer is omitted, never relabelled.
- ensures-1: availability is honest. InStock only when is_purchasable
  and is_in_stock are both true; a dry-run, not purchasable product
  says OutOfStock. Woo native Product markup is corrected in place
  through woocommerce_structured_data_product, so a product page keeps
  exactly one Product node, with aggregateRating and review stripped.
- ensures-2: destination pages emit BreadcrumbList (Home, Destinations,
  destination term, all real URLs) and an ItemList of the same published
  products the page lists, price order, capped at the page's own 100.
- ensures-3: the home page emits Organization with name and url only
  (no invented logo, address, rating or review) and WebSite with a
  SearchAction whose target is the real, QA-proven search URL
  /?s={search_term_string}&post_type=product.
- ensures-4: JSON is encoded with JSON_HEX_TAG, JSON_HEX_AMP,
  JSON_HEX_APOS and JSON_HEX_QUOT, so a product name containing markup
  cannot break out of the script element. Staging noindex, dry-run and
  the purchasable filter are untouched.
- failure-1: unknown never PASS. Unpublished product, non-numeric price
  or unproven currency means no Offer; an empty destination means no
  ItemList; a failed encode prints nothing.
- forbidden-1: invented ratings, reviews, logo, address, price or
  availability, InStock for a not purchasable product, duplicate
  Product nodes, live changes, secrets.
| requires-1 | test:tests/test_story67_structured_data.py::test_derived_product_offer |
| ensures-1 | test:tests/test_story67_structured_data.py::test_no_instock_lie_no_rating |
| ensures-2 | test:tests/test_story67_structured_data.py::test_destination_breadcrumb_itemlist |
| ensures-3 | test:tests/test_story67_structured_data.py::test_home_org_website_search |
| ensures-4 | test:tests/test_story67_structured_data.py::test_escaping_and_noindex_unchanged |
| failure-1 | test:tests/test_story67_structured_data.py::test_derived_product_offer |
| forbidden-1 | test:tests/test_story67_structured_data.py::test_no_instock_lie_no_rating |
QA clause: structured-data, in all 4 views. It parses every JSON-LD
block on the product, destination and home pages and asserts honest
USD OutOfStock offers, BreadcrumbList and ItemList on the destination,
name/url-only Organization and the real SearchAction on home, no
InStock, rating or review anywhere, and staging noindex still present.
