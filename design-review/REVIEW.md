# Stitch redesign v2 — for Sohail review, NO theme build yet

Screens (Stitch, from DESIGN-REQUIREMENTS.md):
- stitch-v2/desktop-home-top.png / desktop-home.png (full page)
- stitch-v2/mobile-home-top.png / mobile-home.png (full page)
- stitch-v2/desktop-destination-top.png / desktop-destination.png (full page)

## Inspection truth
Playwright MCP desktop/mobile/light/dark/headed on saily.com: every attempt
Cloudflare bot challenge HTTP 403 "Just a moment..." (re-verified 2026-12-20
16:42 UTC, screenshot evidence in screenshots/). No visual screenshot proof of
Saily itself exists; DRD patterns reconstructed from fetched public page text
(home FAQ: activation on arrival, keep number, regional/global plans,
support, security features) + known layout pattern, labelled pattern not
observed. Parent live browser can visually re-verify if Sohail wants exact
section order checked.

## Design defects to fix before build (harsh review)
1. Invented claims in mock: "190+ countries", Japan "SoftBank & KDDI",
   US "AT&T & T-Mobile", all prices, "5G Ready". Mock data only — build must
   derive destinations/prices/networks live from published products and show
   nothing unproven. DRD section 0/4 already forbids; enforce in contract.
2. Logo mark differs desktop vs mobile (hexagon vs asterisk) — one mark.
3. Mobile plan card inside hero makes hero very long; consider search +
   chips only, plan card below fold.
4. Destination page fine print present (fair-use, hotspot, validity) — good,
   keep, add speed cap + activation rule from real plan data.

## Decision needed from Sohail
Approve direction (yellow/black, search-first, plan-picker) with fixes above,
or reject with what to change. Theme build starts only after approval.
