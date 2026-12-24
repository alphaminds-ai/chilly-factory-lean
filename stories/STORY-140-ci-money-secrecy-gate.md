# Story 140: CI guardrail for supplier secrecy and money safety

Sohail approved order 2026-12-23: CI workflow setup first as one
small story, then US-09 header follow-up. Test2 only, live parked,
dry-run ON, Version 1 paused. Story 125 stays in async repair and
does not block this line.

Contract:
- Risk-tiered PR and deploy gate in
  scripts/factory/money_secrecy_gate.py, wired into ci.yml and
  staging-deploy.yml. Actions stay pinned by full commit SHA.
- The gate MUST fail when raw supplier cost, a supplier key, an
  activation secret, or personal data reaches a public response, a
  language-model tool, a log, or a partner/customer screen.
- Detection MUST track taint through assignments and multi-line
  sink statements; simple text search alone is not enough. Prose
  warnings and boolean key-presence checks MUST NOT false-fail.
- Repair 9 (2026-12-24): detection is a balanced PHP/JS parser and
  AST taint evaluation, not regex operand stripping. Doubly
  parenthesised comparison operands containing calls and
  non-sensitive double-quoted literals in comparisons MUST pass;
  bareword array interpolation ($plan[wholesale_cost]) and an
  assignment hidden inside a comparison operand whose target is
  later sunk, same-file or cross-file, MUST fail.
- Repair 10 (2026-12-24): container element origins are tracked by
  exact element path at any depth, same-file and cross-file,
  including array literals with generic keys, nested arrays and
  object property chains, and the $GLOBALS element form. Safe
  sibling fields and a clean element overwrite MUST pass. JS
  textContent, wp_localize_script and wp_add_inline_script are
  browser-exposure sinks; var_export, fwrite, fputs, syslog,
  trigger_error and wp_die are log/screen sinks. access_token,
  bearer_token, private_key, client_secret, vendor_cost,
  vendor_key and purchase_price are sensitive sources, and LLM
  tool naming (send_to_llm, call_llm_tool) is a language-model
  sink. Each class has bad and safe fixtures through check().
- Repair 11 (2026-12-24): array_push container origins,
  destructuring from a container variable at any depth, bracket
  textContent, insertAdjacentHTML and refresh_token MUST fail
  same-file and cross-file, with safe siblings passing. CI and
  deploy scan changed files plus dependents: the whole deployable
  tree is context, and a hit is reported when the change touches
  its source or sink, creates it against the base tree, or adds
  the enabling call/hook; rollback workflow_dispatch with an
  empty before sha scans with an empty diff instead of failing.
  Source synonyms include secret, token, password, credential,
  webhook_secret, api_secret, supplier_rate, partner_cost,
  net_cost, trade_price, buy_rate, margin, activation_link, eid,
  imsi, msisdn, email, phone, full_name, dob, iban and
  card_number. Sinks include mail, PHPMailer send, URL
  file_get_contents, shell exec, meta/option writes, wpdb writes,
  wp_redirect, _e, AI tool/embedding calls, and JS alert, axios,
  XHR, sendBeacon, WebSocket, storage, cookie, location,
  postMessage, setAttribute, dataset and input.value. Flows
  include define(), getter methods, immediately-invoked closures,
  numeric intval disclosure, JS map/Promise/class property.
  Billing, money, balance, credits, topup, invoice, api-keys,
  auth and transactions paths and debit_wallet, issue_refund,
  process_payout and charge_card content are high risk.
- Schema, payout, refund, supplier adapter, wallet, ledger,
  checkout, and provisioning changes are high risk and MUST NOT
  auto-merge without the policy-approved label, which is applied
  only after green checks plus independent reviewer and security
  PASS on the exact head.
- Bad fixtures in tests/test_story140_money_secrecy_gate.py MUST
  prove each sink class fails; good fixtures MUST pass.
- Unknown is never PASS: unreadable diff or file fails closed.
- Forbidden: live deploy, real payment, provisioning, payout,
  refund, secret values in code, logs, or evidence.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 140.
Story ask: does Story 140 block supplier-secrecy and money-safety
leaks in CI and deploy on test2, at exact head?
- ASK: each gate names question, who, Story 140, head.
- CHECK: CI, bad-fixture tests, reviewer, security, deploy smoke.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, no secret values.
- PICK: merge and deploy, repair, US-09 header next, park, owner.
