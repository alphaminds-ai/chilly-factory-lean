# Story 159: supplier adapter fixtures (dry-run, no live supplier call)

Issue 244. Ready 2026-12-26 17:42 Asia/Dubai, after Story 158
dead-letter and governance merge. Dry-run stays on, test2 only,
live parked. No live supplier call, no real key, no order,
provisioning, payout, refund or supplier spend in this story.
Deterministic synthetic fixtures only, so later provisioning work
can be built and tested without touching a supplier.

Current truth: eSIMAccess catalogue rows are already validated by
EsimPackage (packageCode, slug, name, locationCode, locationName,
volume in bytes, duration, retailPrice in 1/10000 currency units,
currencyCode) and generic supplier rows by SupplierRow (sku,
destination, data_mb, validity_days, price_cents, currency). No
Multibyte adapter or response shape exists in this repo yet, so
the Multibyte fixture reuses that generic row shape and is
labelled synthetic everywhere; it claims no real Multibyte field,
price, coverage or fee.

## Contract
- The fixture layer parses a synthetic eSIMAccess-shaped payload
  and a synthetic Multibyte-shaped payload into one allowlisted
  plan shape: supplier, id, name, destination code and name,
  data_mb, validity_days, price_cents and currency. Cases covered:
  success catalogue, empty catalogue, malformed payload,
  timeout/error shape, duplicate plan, destination mapping and
  price/currency handling in integer minor units.
- Money is integer minor units only. eSIMAccess retailPrice in
  1/10000 units converts to cents only when exact; a price that
  is not an exact integer number of cents is quarantined, never
  rounded. String, float, bool, zero, negative and over-cap
  prices are quarantined, never coerced. Settlement currency is
  USD only; wrong currency is quarantined.
- Malformed rows, missing or invalid destination, HTML or script
  in names, oversized text and non-integer data or validity are
  quarantined and counted; one good row beside bad rows still
  parses. Destination codes are capped at 32 characters and
  destination names at 200, so an oversized code is quarantined
  and can never become the destination name; double-quote and
  backtick attribute-breakout characters in display text are
  quarantined too. A malformed, oversized, timeout or error
  top-level payload fails closed with a fixed error result and
  no plans; supplier error text is never echoed.
- Duplicate ids: an identical repeat is quarantined once; a
  repeat with a different price or destination quarantines both
  rows, so no ambiguous price can survive. Ids are compared
  case-insensitively, so a case-variant repeat cannot smuggle
  the same plan in at a second price.
- Redaction is by allowlist: only the fixed plan keys are copied
  out of a supplier row. Secret, API key, raw supplier cost and
  activation fields, nested or renamed, never reach the
  customer, partner, public, log or language-model view, because
  every view is built from the same allowlisted plan array.
  Tests prove the synthetic marker values and field names are
  absent from every view.
- Limits, stated plainly: this is a fixture parser only. It is
  not wired into WordPress, WooCommerce, checkout or any supplier
  sync, it publishes nothing, and it proves nothing about a real
  Multibyte shape, real prices or real coverage. Wiring,
  provisioning and any live call are later stories under their
  own contract and approval.

## Evidence
- Unit: tests/test_story159_supplier_fixtures.py in tests/run.py,
  executing the PHP fixture parser for success, empty, malformed,
  timeout/error, oversized, duplicate, destination mapping,
  integer minor-unit price, quarantine matrix and
  secret/cost/activation redaction across every view.
- CI green on the exact head, independent reviewer and security
  verdicts on the exact head, maximum two repair rounds. No
  merge or label by the builder.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 159.
Story ask: does Story 159 add deterministic synthetic supplier
fixtures with quarantine and redaction proof at the exact head,
without any live supplier call, key, order or spend?
- ASK: each gate names question, who, Story 159, head.
- CHECK: CI, reviewer, security evidence at exact head, stale
  or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, proof values, no secret values in
  the record.
- PICK: owner merges and deploys test2 only on Sohail decision,
  else repair, next, park or discard.
