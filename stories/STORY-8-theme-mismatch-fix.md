# Story 8 Theme mismatch fix (Sohail phone screenshot 2026-12-20)
Risk: high (hooks, enqueue, JS). Dry-run, test2 only, no live/payment.
Root cause: block theme style.css was never enqueued on the frontend, so
hero artwork/white card/pill search/tabs/cards CSS never loaded; only the
plugin tokens.css loaded and collided on .chilly-card. Navigation block
auto-listed pages (Sample Page, V2 Hello). Dark was prefers-color-scheme
only, no visible toggle.
## Contract (Rattle: requires/ensures/invariants/forbidden)
- WHEN any frontend page renders, theme SHALL enqueue its own stylesheet
  and toggle script (single writer, versioned). Evidence: test_story8 +
  smoke computed styles.
- WHEN rendered 390/1440, hero SHALL show artwork background, white
  rounded card, eyebrow pill, pill search with dark button inside, white
  chips, Stitch spacing/typography. Evidence: smoke computed-style
  compare vs approved tokens + screenshots mobile/desktop.
- WHEN header renders, nav SHALL be explicit Destinations / How it works /
  Help centre anchor links only; Sample Page and V2 Hello SHALL NOT appear.
- WHEN user taps the visible theme toggle, html data-theme SHALL flip
  light/dark, persist in localStorage, survive reload, aria-pressed
  SHALL reflect state; first visit SHALL follow prefers-color-scheme
  with no flash (early inline script before paint).
- WHEN dark, body/card/search/tabs SHALL use dark tokens, yellow CTA
  black text invariant holds in both schemes.
- WHEN sections render, cards SHALL be white/dark-surface rounded cards,
  tabs a pill container with dark active tab, fine print a card grid;
  mobile columns SHALL stack, no horizontal overflow.
## Forbidden
Invented countries/carriers/prices, copied assets, page builders,
weakening gates, personal email, live changes.
## Metrics
metrics.csv row story-8, unknown unknown.
