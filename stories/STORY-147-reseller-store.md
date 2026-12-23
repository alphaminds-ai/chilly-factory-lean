# Story 147: reseller store provisioning, dry-run simulation

Sohail 2026-12-23 20:29 Asia/Dubai: create two to three stores and
simulate the test. Partner page had wallet and markup only; store
provisioning, storefront setup were missing. Test2 only, live parked,
dry-run ON, no real payment, provisioning, payout, refund or supplier
order. Resellers never get wp-admin or supplier access.

Risk: high (auth, options, user meta, SQL, wallet debit simulation).

- WHEN a chilly_reseller saves a store, system SHALL claim one unique
  slug atomically, store name, cosmetic hex colour and PNG/WEBP https
  logo URL only, and reject reserved, taken, SVG, JPG and bad colour.
- WHEN anyone opens /store/<slug>/, system SHALL show that store name,
  colour and logo with destinations and cheapest published plan per
  destination derived live from published products, priced at the
  published price plus the owner markup in integer cents.
- System SHALL never render supplier cost, supplier key or supplier
  meta on partner or storefront pages.
- WHEN the owner simulates one dry-run order, system SHALL recompute
  the price server-side, debit the prepaid wallet conditionally,
  insert one order row and one ledger row, and replay SHALL debit
  nothing twice. Low balance SHALL debit nothing.
- Checkout from a store SHALL stay dry-run disabled.
- One store per reseller in this story. API keys, CSV, team invites
  and multi-store stay later stories, named not built.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 147.
Story ask: does Story 147 prove three throwaway reseller stores end
to end dry-run on test2, at exact head, without supplier leakage?
- ASK: each gate names question, who, Story 147, head.
- CHECK: CI, reviewer, security, Playwright screenshots exact head, stale unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, simulation summary, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
