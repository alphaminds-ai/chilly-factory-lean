# Story 169: partner API keys plus CSV preview (dry-run)

Issue 267. Ready 2027-01-01 (Asia/Dubai), after Story 168
merged. Approved by Sohail on 2027-01-01 under the standing
approval recorded on issue 267: fresh clones for factory
stories through 2027-01-02, edit, test, commit and push
story branches, test2 only, dry-run on, no live, no real
money. Dry-run ON, test2 only, live chilly.red parked and
untouched. No real payment, provisioning, supplier order,
refund or payout. No supplier call.
Fixture proof is not live supplier proof.

Current truth: Story 147 gives a partner in the
chilly_reseller role one store with an owner markup, and
the store catalogue prices published products through
ResellerStore::priceCents. Nothing yet lets a partner
manage API keys for their own store, or export their own
catalogue prices as a CSV after a preview and an explicit
consent step. This story is those two things, internal
service layer only.

## Contract
- A partner in this story is a user in the chilly_reseller
  role who owns one store. API keys belong to one owner
  and are bound to that owner on every read and write.
- Create is by the owner themself in the chilly_reseller
  role only: an administrator creating for someone else, a
  customer, another partner and an anonymous or malformed
  actor are forbidden. Create validation is in the pure
  core: a positive integer owner, a label of 1 to 64
  trimmed characters with no control characters, and an
  idempotency key in the wallet service key shape.
- The secret is generated in the WordPress layer with
  random_bytes. Only its sha256 hash and a visible
  non-secret prefix (chk_ plus 8 hex characters) are
  stored. The secret is returned exactly once, only in
  the successful create result, and that rule is enforced
  in the service layer: a replay with the same idempotency
  key and the same payload returns a duplicate with
  metadata only and no secret, and the same key with a
  different payload is a mismatch with no secret. The
  payload hash is the core sha256 over the owner and
  label.
- A dedicated reveal service always refuses, for every
  actor including the owner, because no plaintext secret
  is stored anywhere; the refused attempt is audited, so
  a second reveal attempt fails closed the same way.
- List returns metadata only (key id, owner id, label,
  prefix, state, and the created, revoked and last-used
  timestamps), never a secret and never a hash. The owner
  themself may list their own keys; an administrator
  (administrator role with manage_options exactly true)
  may list metadata for a named owner only. Wrong owner,
  customer and anonymous actors are forbidden.
- Revoke is the owner themself only; an administrator is
  metadata-only in this story, so an administrator revoke
  is forbidden. The state update is conditional
  (active to revoked only), and a repeat revoke is
  refused.
- Verify is an internal service function only, with no
  public endpoint in this story: the core parses the full
  secret, the key is found by its prefix, the presented
  hash is compared with hash_equals against the stored
  hash, and only an active key verifies. A revoked key or
  a wrong secret fails, a verify by anyone but the owner
  is forbidden, and a successful verify stamps
  last_used_at.
- Key states are active and revoked, with revoked
  terminal. Every create, reveal, revoke, verify, preview
  and download outcome appends one insert-only audit row
  to this story's own audit table with allowlist fields
  only (owner, actor, key id, operation, state,
  timestamp). No secret, hash, label, payload or catalogue
  data is ever written to the audit table or returned in
  any view. Listing appends no audit.
- CSV rows are priced by the pure core through
  ResellerStore::priceCents and ResellerStore::markupOk;
  markup math is never duplicated. The core validates
  each row: a positive integer product id, a non-empty
  destination and plan, a non-negative integer base
  price, USD only and a markup in bounds. The published
  only rule is enforced by the WordPress query layer.
- The WordPress gathering layer reuses the existing
  chilly_store_catalogue query for published WooCommerce
  products (it never reads supplier cost or key meta) and
  takes the owner markup from the chilly_markup_percent
  user meta, the same source as Story 147.
- Preview returns the row count, the clean rows with
  allowlist fields only (product id, destination, plan,
  price in cents, currency) and a consent token, and
  records a one-time consent for that owner plus the
  catalogue fingerprint (the core sha256 over the markup
  and the canonical clean rows). A download is generated
  only from a granted consent: at download time the
  catalogue is rebuilt and re-fingerprinted, and if the
  catalogue or the markup changed since the preview the
  download is refused and a new preview is required. A
  replayed download with the same consent fails, because
  the consent is consumed by a conditional update before
  the CSV is built.
- CSV text is the header plus allowlist columns only:
  no supplier cost, no base price, no other partner data
  and no secrets. Fields are escaped per CSV rules, and
  text fields starting with =, +, - or @ are prefixed
  with a single quote so a spreadsheet can never treat
  them as formulas.
- Tables, migration and downgrade SQL live in the pure
  core with table-name guards, the test2 host gate, and
  current-user wrappers like sibling stories. The keys
  table stores no column that can hold a plaintext
  secret.
- No public trigger: no REST, AJAX or form for the key
  or CSV paths; the only boundary is the internal service
  functions and their current-user wrappers, like
  Stories 156 to 168.
- Proof follows the sibling test2 proof marker pattern
  with counts proven against seeded fixture rows for
  fixture partner 999070, run through the existing deploy
  smoke. Proof is failure-safe (Story 166 lesson): the
  wrapper guards the proof, any error records diagnostics
  in the proof record and never breaks the site, and a
  failed proof is retryable because only a record with
  complete = 1 makes later loads skip the proof; there is
  no truthy failed option blocking a retry. The proof's
  expected audit count for its fixture owner is 25,
  derived in the proof docblock from its exact sequence
  of audited outcomes.
- Library-first note: this story reuses Result.php for
  domain failures, ResellerStore::priceCents and
  ResellerStore::markupOk for all markup pricing, the
  wallet service idempotency key shape for validation,
  chilly_store_catalogue for the published catalogue, the
  chilly_markup_percent user meta from Story 147, and PHP
  random_bytes, hash and hash_equals for secret
  generation, hashing and comparison. Hand-rolled
  remainder, with reasons: the key state machine (active
  to revoked) and the CSV consent fingerprint are small
  domain rules of this story that no existing library or
  service in this codebase models; both live in the pure
  core and are exhaustively unit tested.
- Limits, stated plainly: this is a dry-run on test2 with
  fixture proof only; no key authenticates any public
  endpoint in this story, no real money moves, and no
  provisioning, payout or supplier order is proven or
  attempted.

## Evidence
- Unit: tests/test_story169_partner_api_keys_csv.py in
  tests/run.py discovery, executing the PHP core for the
  authorisation matrix (create, list, revoke, verify,
  CSV), validateCreate (owner, label and key rules), the
  secret shape, hash and prefix rules, the payload hash,
  the allowlist key view with an unknown state dropped,
  CSV row validation and pricing through ResellerStore,
  catalogue fingerprint stability and change, CSV
  escaping and the formula guard, and create/drop SQL
  table-name guards; plus a WP-layer execution fixture
  (tests/run-story169-wp-layer.php) that runs the real
  plugin under stubs and asserts the proof completes and
  a direct create, verify, list isolation, revoke and CSV
  preview, consent and download sequence behaves as
  contracted, with a replayed download failing.
- Test2 proof marker data-partner-keys-proof asserted by
  staging smoke: created, secret once, duplicate,
  mismatch, invalid 1, forbidden 9, reveal refused, list
  isolation with administrator metadata, verify, revoked
  with revoked verify refused, CSV rows 2, preview,
  consent required, download, replay refused, changed
  fingerprint refused, redaction, audit 25, migration
  repeat and downgrade shadow drop.
- Independent reviewer and security verdicts on the exact
  head, green checks (php-wpcs-and-unit,
  preview-screenshots), maximum two repair rounds. No
  merge or label by the builder.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 169.
Story ask: does Story 169 add partner API keys and a CSV
price preview on test2 at exact head that lets only a
chilly_reseller owner create a key whose secret is shown
exactly once with only a hash and prefix stored, refuses
every reveal, lists metadata to the owner and to an
administrator for a named owner only, revokes by the
owner only, verifies an active key internally by prefix
and hash_equals, prices the partner's own published
catalogue through ResellerStore under a preview plus
one-time fingerprint-bound consent before any CSV
download, audits every key, preview and download outcome
with allowlist fields only, and exposes no secret, hash,
supplier cost or other partner data, without any real
payment, provisioning or supplier call?
- ASK: each gate names question, who, Story 169, head.
- CHECK: CI, reviewer, security, smoke proof exact head, stale
  or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, proof marker values, no secrets.
- PICK: owner merges and deploys test2 only on Sohail decision,
  else repair, next, park or discard.
