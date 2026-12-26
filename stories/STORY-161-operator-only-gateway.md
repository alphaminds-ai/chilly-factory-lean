# Story 161: Operator-only SweepRoute gateway (supersedes cloud-direct)

Sohail 2026-12-27 architecture correction: test2 WooCommerce talks
only to the self-hosted operator node container on the mini PC.
It must never call the Cloudflare Worker/backend directly for
invoices, status, credentials or webhooks. Cloud is the
non-custodial software/control plane for operators only; it is not
merchant-facing and it is not the operator. The operator container
maps merchants/downstream apps, issues merchant API access and
webhook secrets, receives invoice calls, watches/sweeps, and sends
signed webhooks to test2.

Flow: test2 to operator node to chain / cloud control plane
(operator-facing only). Never test2 to cloud.

## Contract (operator node, read from sohail-adnan/sweeproute-node)
- POST /api/v1/invoices on the operator hostname only
  (operator-testnet.blackbyte.net via Cloudflare Tunnel, path-pinned
  ingress; dashboard/admin stay Tailscale-private, 404 public).
- Auth: X-API-Key header with the operator-issued merchant key
  (wp-config constant CHILLY_SWEEPROUTE_API_TOKEN, never printed).
- Body: {chainId 84532, orderId made of the words test2-order-
  followed by the WooCommerce order identifier, baseAmount
  smallest-units string, expiresMinutes 60}. Recipient, operator
  collector, fee mode and webhook URL/secret live on the operator
  project, never sent by the merchant app.
- Response: {payment {id uuid, chainId, tokenAddress,
  tokenDecimals, depositAddress, orderId, baseAmount,
  expectedAmount, receivedAmount, platformFee, operatorFee,
  netAmount, feePayerMode, status, confirmations}, checkoutUrl}.
  Plugin fails closed unless chain/token/decimals/order/amounts
  match exactly and split sums to expectedAmount. Merchant-absorbs
  only: expectedAmount must equal the order total.
- Webhook: X-SweepRoute-Signature header carrying t equal to the
  timestamp and v1 equal to the hexadecimal signature, computed as
  HMAC-SHA256 over the timestamp, then a dot, then the raw body,
  with the operator-issued webhook secret
  (CHILLY_SWEEPROUTE_WEBHOOK_SECRET), event payment.complete,
  payload {eventId uuid, event, paymentId uuid, chainId,
  receivedAmount string, confirmations}. Exactly-once completion
  rules from Story 160 are unchanged.
- No cloud Worker hostname, default or allowlist anywhere in the
  plugin. Endpoint host allowlist is exactly the operator hostname
  (CHILLY_SWEEPROUTE_ALLOWED_HOST may override for a renamed
  operator host, never a cloud host: workers.dev and
  sweeproute-testnet.blackbyte.net are refused in code).
- Test2 only, dry-run provisioning on, Base Sepolia test USDC, no
  live chilly.red, no real money, no mainnet.

## Evidence required
Clause-first failing test, then implementation; independent
reviewer + security verdicts on exact head; green CI exact head;
no blind merge; test2 deploy only with rollback (deactivate +
remove constants + tunnel ingress removal). Unknown is not a pass.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 161.
Story ask: does Story 161 make test2 talk only to the self-hosted
operator node, never directly to the cloud backend, fail-closed
on every bad payment signal, without live or real money?
- ASK: each gate names the question, who is asked, Story 161 and the exact head.
- CHECK: continuous integration, reviewer and security evidence at the exact head, stale or unknown evidence never passes.
- DECIDE: PASS only on green evidence, otherwise FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json.
- SAVE: verdicts, run identifiers and proof values in the record, with no secret values anywhere.
- PICK: the owner merges and deploys test2 only after green checks and fresh verdicts, else repair, park or discard next.
