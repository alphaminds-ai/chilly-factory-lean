# Story 160: SweepRoute WooCommerce gateway, test2 test merchant only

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
string, confirmations}. The cloud invoice has no expiry field;
late-payment policy is therefore: exact amount still completes,
under/over payment fails closed for manual review.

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
- Provisioning is not triggered; dry-run stays on. Exact split
  proof (merchant + operator + platform = paid, deposit zero)
  is SweepRoute-side evidence recorded at proof time, not
  claimed by this plugin.

## Evidence
- Unit: tests/test_story160_sweeproute.py (contract mirror +
  static checks) and plugin tests/run-fixtures.php for php runs.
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
