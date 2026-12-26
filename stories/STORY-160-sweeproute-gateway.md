# Story 160: SweepRoute WooCommerce gateway, test2 test merchant only

> SUPERSEDED 2026-12-27 by Story 161 (operator-only): the
> cloud-direct contract below must not be used. Test2 talks only
> to the self-hosted operator node. See
> STORY-161-operator-only-gateway.md.

Issue 242. Test2 only, live chilly.red parked and untouched.
Dry-run provisioning stays on. No real money, no mainnet, no
provisioning, payout, refund or supplier order. Sepolia test
USDC only. Secrets only as wp-config constants entered by
Sohail (CHILLY_SWEEPROUTE_API_TOKEN,
CHILLY_SWEEPROUTE_WEBHOOK_SECRET); never printed or committed.

Real contract (read 2026-12-26 from sohail-adnan/sweeproute-cloud
and sweeproute-core, not invented): POST /v1/invoices on the
cloud Worker, Bearer token, Idempotency-Key header, body
{chainId 84532, terms{recipient, operatorCollector, orderId,
minGrossAmount string}, webhookUrl, webhookSecret}; response
{id/salt, chainId, orderId, recipient, operatorCollector,
token, expectedDecimals 6, expectedAmount, minGrossAmount,
depositAddress, status, receivedAmount, feeTerms, custody}.
Webhook header X-SweepRoute-Signature "t=TS,v1=HEX",
HMAC-SHA256 over "TS.RAW-BODY", event payment.confirmed,
payload {eventId, event, invoiceId, chainId, receivedAmount
string, confirmations}. The cloud invoice has no expiry field,
so this plugin stores invoice creation time and enforces a
bounded 60-minute testnet payment window: a confirmation after
the window, or for a failed/cancelled/refunded order, fails
closed for manual review and never resurrects the order.

## Contract
- Classic + Blocks checkout gateway, disabled by default.
  Server resolves the order total in integer smallest units
  (string math, no float, no silent rounding). Non-USD orders
  are refused. Browser amount/status is never trusted.
- Endpoint safety: HTTPS only, no userinfo, port 443 or absent,
  no IP literal, host exactly on the allowlist (default the
  cloud Worker host; CHILLY_SWEEPROUTE_ALLOWED_HOST constant
  overrides). SSRF guard fails closed before any call.
- Invoice response is verified field by field (chain, order
  binding, recipient, operator, token, decimals, exact amount,
  salt shape, deposit address, status) before anything is
  stored. Customer is sent to the order-received (thank-you)
  page, where the thankyou hook shows the deposit address, exact
  USDC amount and Base Sepolia network for the unpaid on-hold
  order (the WooCommerce offline-gateway pattern; order-pay only
  serves pending/failed orders, so it cannot show instructions
  for an on-hold order). The order stays on-hold, never looks
  paid before payment. After the remote invoice call the order
  is reloaded and every guard (state, date_paid, method,
  currency, total, stored-invoice binding, gateway enabled) is
  re-run before any meta/status write, so a webhook completion
  or cancellation during the call is never overwritten.
- Signed webhook verifies signature + 300s timestamp window,
  event, chain, invoice binding, event id and exact received
  amount before payment_complete, exactly once: an atomic
  add_option claim per event id, carrying a timestamp and a
  unique per-attempt random part, makes concurrent duplicates
  return duplicate without double-completing. A claim whose
  holder died is taken over by compare-and-swap once stale
  (300 seconds, legacy values included) with the full guard
  re-run; a completion exception or failure releases the claim
  when a fresh load shows the order unpaid; terminal order
  states reject with 400 even behind a held claim. Invalid
  signature, wrong chain, unknown invoice, underpaid and
  overpaid all fail closed and never complete the order.
- Test2 host gate in code: gateway, Blocks and webhook register
  and run only when the home_url host is exactly
  test2.blackbyte.net (never HTTP_HOST), so synced files cannot
  run this testnet gateway on live. Endpoint path is pinned to
  /v1/invoices with no query; the webhook URL is pinned to the
  exact test2 webhook route. Invoice feeTerms (within SweepRoute
  caps), custody none and receivedAmount are verified and the
  fee terms stored on the order as split evidence.
- Database gate hardening: the on-hold compare-and-swap never
  uses a join that one matching duplicate meta row can satisfy.
  Every bound meta key (invoice, expected units, chain, and on
  legacy also payment method, currency and total) must hold
  exactly one row with exactly the bound value, and no date_paid
  row may hold a non-empty value, on both HPOS and legacy stores.
  The per-order advisory lock name is an HMAC of the order under
  the site secret, never predictable from the order id, because
  MySQL lock names are global to the server. The audit note after
  completion is isolated in its own try/catch: a note failure
  still returns ok for that delivery, a retry reads duplicate,
  and a completion that landed despite throwing or returning
  false also reads duplicate with the claim kept, never a 500
  that invites a second completion.
- Split evidence: the invoice response carries feeTerms only
  (flatFeeUsdMicros, platformFeeBps, operatorFeeBps, policyEpoch,
  policySource; sweeproute-cloud responses.rs), no split amounts.
  Expected merchant/operator/platform micro units are computed
  with sweeproute-core ceiling arithmetic, stored on the order,
  sum-checked in the webhook guard, and recorded in the audit
  note with the invoice id. Actual swept balances remain
  SweepRoute-side proof at testnet proof time. An invoice the
  cloud already reports confirmed/swept at the exact amount is
  reconciled through the same exactly-once claim; after expiry
  it goes to manual review instead. Confirmations: the cloud
  watcher sends only at its per-invoice required depth, which is
  not exposed in the webhook/response, so the plugin checks the
  sanity floor of 1. Claim/rejection options are the permanent
  exactly-once record (one small row per event/reason); cleanup
  is manual only, after the order is terminal and retention has
  passed, never automatic. Blocks canMakePayment requires USD
  in both settings and cart totals; the server re-checks.

- Bound-meta and duplicate hardening: the CAS binds every meta
  key the gateway writes (invoice, deposit, expected, recipient,
  chain, fee terms, split merchant/operator/platform, creation,
  expiry, invoice status, received units). First bind requires zero rows for every key, so a
  pre-existing duplicate can never be bound over and then fail
  the webhook CAS after the customer paid; retry and webhook
  require exactly one row per key holding the read-back value,
  and the gateway re-proves exactly-one after save, before any
  redirect or reconciliation. The same invoice meta on two
  orders fails closed (fetch two, never limit one). Duplicate
  means paid with this invoice as transaction id, regardless of
  any claim; paid by another route is manual review, never
  duplicate or ok. Completion success is verified from a
  database-fresh paid order before ok (claim kept); still unpaid
  releases only the exact claim for a retry. Reconciliation uses
  the same raw database claim compare-and-swap as the webhook
  (never cache-based option calls), with ownership and the full
  fresh guard re-verified before completion. Every audit note
  (awaiting, expiry, rejection marker, reconciliation, success)
  is isolated so a note failure never replaces the real result.
  Confirming invoices branch on receivedAmount (partial, exact,
  over): exact inside the window shows payment detected, do not
  pay again, and completes only by confirmation; partial, over
  and late payments fail closed for manual review. The last
  authenticated invoice status and received units are bound meta,
  so revisiting the instructions page for an invoice already
  holding funds shows that warning only, never the deposit
  address or amount; expired instructions likewise show the
  warning only. Attempt time is recorded before the remote
  invoice call and becomes the stored creation time on first
  bind, so the window starts no later than invoice creation; an
  invoice already holding funds with no stored creation time
  goes to manual review with no fresh window. Reconciliation
  recovers a dead claim by the same raw read, stale takeover
  compare-and-swap, ownership re-verify before completion and
  raw-value release as the webhook.
  CAS SQL execution proof: tests/run-cas-db-fixtures.php runs
  the real CAS against a real database in CI (SQLite via PDO,
  documented dialect shims) for HPOS and legacy duplicates,
  first-bind zero rows and exactly-one. Exact MySQL execution
  needs a MariaDB service in the workflow, which the sabotage
  gate forbids without policy approval, so the fixture accepts
  a MySQL DSN from the environment and runs the exact SQL with
  no shim when a coordinator adds that service under approval;
  until then MySQL dialect execution remains unproven, not a
  pass.

- Retry, reservation and completion hardening: one remote
  invoice call per order per minute and one stored paid-exact
  reconciliation attempt per minute, both atomic bounded claims
  (a future attempt timestamp within 300s clock skew rate-limits
  instead of being taken over); a rate-limited bound retry is
  served from stored state and a stored exact payment reconciles
  from stored evidence, never falling through to an unbounded
  remote call. Reconciliation and expiry notes are note-once per
  canonical invoice. Invoice ids are the canonical lowercase
  operator payment uuid for every hash, reservation, claim, note
  key and comparison, and a legacy hex invoice id is refused, and
  the deposit address is reserved for the same order alongside
  the invoice. CAS allowed statuses are per caller: only an
  explicit customer retry may move failed to on-hold; webhook
  (pending/on-hold) and reconciliation (on-hold) never resurrect
  a failed order. The CAS always writes (toggled timestamp, no
  fallback SELECT proof), binds an empty transaction_id and a
  byte-exact total with BINARY status/method/currency, and the
  final completion runs under a transaction row lock held
  through payment_complete and its verification. Webhook bodies
  over 16 KiB and invoice responses over 64 KiB are refused
  before decoding.
- Completion lock covers every row completion depends on:
  order row plus all order meta rows (legacy postmeta total,
  currency, method, transaction, date_paid and bound keys; HPOS
  wc_orders_meta bound keys) and the HPOS operational-data
  date_paid row, locked in one transaction before the final
  CAS, with a locking pre-commit reverify of the completed
  bound state so an inserted duplicate/foreign row rolls the
  completion back instead of being committed over. The
  transaction is exception-safe (finally rolls back if still
  open). Side-effects decision: payment_complete hooks (stock,
  emails) fire inside the transaction before commit; database
  writes roll back on failure, non-database effects such as a
  sent email cannot be recalled, accepted for this testnet
  gateway with committed database state as completion proof.
  A CAS database error (deadlock/lock timeout) is transient:
  claim released, webhook 503 for redelivery, never terminal
  400; zero-row CAS stays terminal. Commit failure rolls back
  first, re-reads outside the transaction, keeps the claim only
  when proven paid by this invoice and releases the exact claim
  when proven unpaid. Reconciliation checks the deposit
  reservation against the deposit re-read exact from the fresh
  bound order, never the entry-captured value. Invoice
  responses use a cap+1 transport limit plus a Content-Length
  check so an over-cap body is refused, never truncated into a
  decodable prefix. Blocks checkout requires cartTotals with
  USD; missing totals fail closed.
- Kill switch: disabling the gateway stops new checkout,
  process_payment and deposit instructions (instructions
  re-read settings fresh and show a do-not-pay warning, never
  the address/amount). Intended exception: a signed webhook
  for an invoice already paid still completes the order, so
  paid funds are never stranded behind the kill switch.

## Evidence
- Unit: tests/test_story160_sweeproute.py (contract mirror +
  static checks), plugin tests/run-fixtures.php and
  tests/run-cas-db-fixtures.php executed in CI php runs.
- CI green on the exact head, independent reviewer and security
  verdicts on the exact head (money/REST = high routing).
  Money stories are never auto-approved: merge, test2 deploy,
  secret entry and Sepolia proof need Sohail decision.
- After merge/deploy: test2 order, Sepolia invoice + payment,
  signed webhook once, exact split, Playwright mobile/desktop
  light/dark screenshots. Unknown is not a pass.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 160.
Story ask: does Story 160 add a testnet-only SweepRoute
gateway bound to the real cloud contract, fail-closed on every
bad payment signal, without live, real money or provisioning?
- ASK: each gate names question, who, Story 160, head.
- CHECK: CI, reviewer, security evidence at exact head, stale
  or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, proof values, no secret values in
  the record.
- PICK: owner merges and deploys test2 only on Sohail decision
  (money story), else repair, next, park or discard.
