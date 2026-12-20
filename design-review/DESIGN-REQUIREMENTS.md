# Chilly storefront — Design Requirements Document (DRD)

Date: 2026-12-20. Status: for Sohail review BEFORE theme build.
Rejected prior design: navy/teal/coral generic theme on test2. Do not reuse.

## 0. Inspection evidence and honest limit

Playwright MCP (official Microsoft, headed + headless) inspected public
saily.com end to end attempt, no login, no purchase:

- Desktop 1440x1000 light, desktop dark, mobile 390x844 light, mobile dark,
  home + destination + destinations + about paths, headed with 12s wait.
- Result every time: Cloudflare bot challenge, HTTP 403, title
  "Just a moment...", security verification page. Screenshots of the
  challenge page saved in `screenshots/` (evidence of block, not design).
- Therefore visual structure below is reconstructed from: fetched public
  page text (home FAQ, destination page with reviews/FAQ/plan offers),
  public search-indexed Saily pages, app-store listing flow, and the
  well-known Saily layout pattern. Anything not directly observed is
  labelled "pattern" not "observed". Parent live browser can re-verify
  visually; this DRD must not claim screenshot proof it does not have.

Legal/brand rule: layout patterns and flow only. Original Chilly copy,
original logo, no Saily/Nord assets, text, reviews, ratings, or claims.
No "200+ destinations", rating, or partner claim unless Chilly data proves it.

## 1. What makes the reference work (patterns to match in quality)

1. One job per screen: search destination -> pick plan -> install -> land online.
2. Search is the hero. Not a banner, not a slider. Destination input is the
   largest interactive element above the fold, with popular destinations
   as one-tap rows/chips directly under it.
3. Bright, confident, friendly: near-white background, saturated yellow
   brand field, black text, pill buttons, big rounded cards (16-24px),
   chunky type. It feels like a consumer app, not a corporate telecom site.
4. Phone-first composition even on desktop: app screenshot/mockup beside
   hero copy, plan cards that look like app list rows.
5. Trust is concrete: ratings, review quotes, press logos, support promise,
   security features — placed after the buying path, never blocking it.
6. Every content page ends in the same plan-picker card + FAQ. No dead ends.
7. Plan choice is a simple list: data amount, validity days, price, one
   radio-like selection, one primary button. No comparison table maze.

## 2. Chilly design system (original, Saily-grade energy)

- Brand field: warm signal yellow `#FFD02E` (hero band, primary CTA fill
  with black text), ink `#101418`, paper `#FFFFFF`, mist `#F6F7F9`,
  line `#E6E8EC`, success `#0E9F6E`, danger `#D64545`.
  Dark mode: ink background `#0E1116`, surface `#171C24`, yellow stays CTA.
- Type: Plus Jakarta Sans (headings, 700/800, tight tracking) + Inter body.
  Display 56/60 desktop, 36/40 mobile; H2 36/42, 28/34 mobile; body 16/26;
  small 14/20; price 20/24 700 tabular numbers.
- Radius: cards 20px, inputs/buttons pill (999px), chips pill, images 24px.
- Shadow: one soft elevation only `0 12px 32px rgb(16 20 24 / 8%)`.
- Spacing: 8pt grid; section padding 96px desktop / 56px mobile;
  container 1200px, gutter 24px; tap targets >= 48px.
- Icons: inline SVG line icons, 24px, 2px stroke, currentColor. No emoji UI.
- Motion: 160ms ease hover lift on cards, accordion 200ms, respect
  prefers-reduced-motion. No parallax, no carousel autoplay.

## 3. Header (all pages)

- Sticky, paper/blur, height 72 desktop / 64 mobile, bottom hairline on scroll.
- Left: Chilly wordmark (original). Centre nav: Destinations, How it works,
  Help. Right: currency selector (USD default, remembered), Log in (ghost),
  Get the app / Get eSIM (yellow pill).
- Mobile: wordmark, currency, hamburger -> full-screen sheet with nav,
  popular destinations, log in, primary CTA pinned bottom.
- States: focus-visible 3px ink outline offset 2px; active nav underline.

## 4. Home page, section by section

1. **Hero (yellow band, rounded bottom corners 32px):** eyebrow chip
   "Travel eSIM, ready before you fly"; H1 original: "Land connected.
   Skip the roaming bill."; subline one sentence; **destination search**
   white pill, search icon, placeholder "Where are you travelling?",
   autocomplete dropdown (flag, country, "from $X" live from products),
   keyboard navigable, empty state "No match — try a country or region".
   Under search: popular destination chips (live from published products).
   Right/below: phone mockup showing Chilly plan list (original UI art).
   Trust row under hero: rating only if real, "Instant delivery",
   "Keep your number", "24/7 human support" — only claims Chilly can prove.
2. **Popular destinations:** heading + search-repeat small; grid of
   destination cards (flag in circle, country, from-price, chevron),
   4 cols desktop / 2 tablet / 1-col list rows mobile. Data live from
   WooCommerce categories/products, never hardcoded. "View all" link.
3. **Regional & global plans:** 3 large cards (Europe, Asia, Global style
   regions from real catalogue) with country count and from-price.
4. **How it works:** 3 numbered steps with phone illustrations:
   pick destination & plan -> install by QR/app in minutes -> plan starts
   when you land. Each step one line of body copy max.
5. **Why Chilly:** 4 feature cards (instant QR delivery, keep your number,
   hotspot allowed where plan says so, top up anytime) + honest fine print
   link. No copied security claims.
6. **App / install showcase:** dark ink band, phone mockup, QR install
   explanation, store badges only when real apps exist; otherwise
   "Works with QR install — no app required" if true.
7. **Reviews:** only real Chilly reviews; until then replace with
   "Built for travellers" proof points. Never fake ratings/logos.
8. **FAQ:** accordion, 6-8 questions (compatibility, activation timing,
   keep number, hotspot, top-up, refund policy), details/summary native.
9. **Final CTA band:** yellow, H2 + search repeat + primary button.
10. **Footer:** ink background; columns Destinations / Company / Help /
    Legal; currency + language; payment marks only if accepted;
    copyright; no personal email displayed.

## 5. Destination page (the money page)

- Breadcrumb, flag + H1 "eSIM for {Country}", one-line promise,
  rating/claims only if real.
- **Plan picker card** (sticky right rail desktop, full-width mobile,
  sticky bottom bar with selected price + CTA on mobile):
  plan rows radio-style: data (1/3/5/10/20 GB, Unlimited where real),
  validity days, price, per-GB hint, "Most popular" tag on one row,
  selected row ink border + yellow tint. Fine print under picker:
  speed cap / fair-use throttle, hotspot, network, activation rule —
  shown before checkout, never hidden (Sohail standing rule).
- Coverage/network facts, compatibility checker entry, how activation works,
  FAQ specific to destination, related destinations, reviews if real.
- Checkout entry is one button; no login wall before plan selection.

## 6. Flows (public, no purchase in inspection)

Search -> destination -> plan select -> checkout entry; header nav;
mobile menu; FAQ accordion; currency switch; footer links; 404 with
search; empty search; loading skeleton for destination grid;
error state if catalogue empty ("Plans updating — check back shortly",
never fake products).

## 7. Responsive + dark contract

- Breakpoints: 1200 / 900 / 640. No horizontal overflow at 390 or 1440.
- Mobile: single column, search full width, destination list rows,
  sticky plan CTA, tap targets >=48px, type scale above.
- Dark: prefers-color-scheme tokens for every surface/text/border;
  yellow CTA unchanged with black text; images/mockups adapt or sit on
  mist cards. Both modes screenshot-verified before Done.

## 8. WordPress implementation contract (after design approval only)

- Native block theme: theme.json tokens = section 2, templates
  front-page / archive destination / single destination / page / 404,
  parts header/footer, patterns hero-search, destinations, regions,
  steps, features, faq, cta — core blocks only, Site Editor editable.
- Dynamic data: destination cards, from-prices, plan rows derive live
  from published WooCommerce products/categories. Nothing hardcoded.
- Rattle discipline: each clause above maps to a Playwright assertion or
  screenshot (mobile/desktop, light/dark, overflow <=1px, search present,
  plan rows from products, fine print visible). Builder cannot weaken.
- Rust principles: typed value objects for money/plan, invalid theme or
  token state unrepresentable, single-writer activation, strict types,
  PHPStan level 6, sabotage/secret gates, serialized test2 deploy + smoke.
- Accessibility: WCAG AA contrast (yellow+black passes, yellow+white banned),
  focus visible, aria labels on search/menu/accordion, alt text, landmarks.

## 9. Stitch brief (what was sent)

Generate DESKTOP home + MOBILE home + DESKTOP destination page for
"Chilly" using sections 2-7 verbatim as prompt constraints, original copy,
yellow/black consumer-app energy, search-first hero, plan-picker card.
Design review by Sohail before any theme code changes.
