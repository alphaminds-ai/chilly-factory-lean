# Story 141: PayRam connector plugin skeleton (dry-run only)

Risk: high (money, secrets, REST webhook, options/meta). Test2 only.
Dry-run ON, live parked, Version 1 paused. No real payment, no live
PayRam call, no supplier order in this story. Interface test report
2026-12-23 (evidence-full-interface-test) is the entry point: plain
checkout stays guarded, Pay button disabled, nothing here changes it.

## Contract
- WHEN an admin opens settings, the system SHALL require
  manage_options, SHALL save through the Settings API nonce, and
  SHALL never echo a saved API key or webhook secret back.
- Secrets SHALL come from wp-config constants entered by Sohail
  (CHILLY_PAYRAM_API_BASE, CHILLY_PAYRAM_API_KEY,
  CHILLY_PAYRAM_WEBHOOK_SECRET) or masked options, constants first;
  no secret value in code, tests, logs, or this contract.
- WHEN an order is mapped, the invoice reference SHALL be
  deterministic per order id, amount integer USD cents, network a
  validated slug, expiry recorded on the order.
- Permanent deposit address SHALL be one per account per network,
  stored once and reused; in dry-run no address is created and no
  HTTP call is made.
- Live HTTP calls SHALL require enabled AND dry-run off AND the
  wp-config live switch AND base and key present; anything missing
  returns the dry-run stub. Endpoint paths and the HMAC signature
  scheme are unverified design assumptions until Sohail confirms
  them against his PayRam instance documentation.
- WHEN a webhook arrives, signature verification SHALL fail closed
  (empty secret, stale timestamp, bad HMAC all reject, constant-time
  compare) before any parsing or credit.
- WHEN a verified event is exact, it SHALL credit once: the event
  row insert with unique event_id happens before credit, duplicate
  deliveries return duplicate and credit nothing.
- WHEN a verified event is underpaid, overpaid, late, wrong-network,
  or for an unknown invoice, it SHALL enter a named review state,
  add an order note, and never auto-credit or fulfil.
- In dry-run, an exact verified event SHALL record proof only: no
  payment_complete, no fulfilment, no provisioning.
- Bad fixtures (float/string/bool amount, missing fields, wrong
  signature, replay) SHALL be covered by tests and never credit.

## Forbidden
Real payment, live PayRam calls, live deploy, supplier order,
secret values anywhere in the repo, weakening any gate, touching
checkout behaviour or the interface-test defects in this story.

## Evidence
tests/test_story141_payram.py (fixtures + source guards), plugin
fixture script wp-content/plugins/chilly-payram/tests/run-fixtures.php
for a php runtime, local CI, GitHub CI on the exact head, independent
reviewer and security verdicts on the exact head before merge.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 141.
Story ask: does Story 141 add a dry-run-only PayRam connector skeleton on test2, at exact head, with no live call or real payment?
- ASK: each gate names its question, who is asked, Story 141 and the exact head.
- CHECK: local CI, GitHub CI, reviewer and security evidence checked at exact head; unknown stays unknown.
- DECIDE: PASS only on green checks with reviewer and security PASS at exact head; FAIL-repair on red, PARK-decision for money, live, secrets or big choices, DISCARD-rewrite if unsafe.
- SAVE: pull request, run ids, verdicts and metrics saved as record links, no secret values.
- PICK: next owner lane picked for merge and test2 deploy, repair, park or discard.
