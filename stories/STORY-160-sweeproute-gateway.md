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
  stored. Customer is sent to the order-pay page showing the
  deposit address, exact USDC amount and Base Sepolia network;
  the order stays on-hold, never looks paid before payment.
- Signed webhook verifies signature + 300s timestamp window,
  event, chain, invoice binding, event id and exact received
  amount before payment_complete, exactly once: an atomic
  add_option claim per event id makes concurrent duplicates
  return duplicate without double-completing. Invalid
  signature, wrong chain, unknown invoice, underpaid and
  overpaid all fail closed and never complete the order.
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
