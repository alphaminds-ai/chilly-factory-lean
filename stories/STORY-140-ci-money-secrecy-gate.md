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
  empty before sha scans with an empty diff instead of failing
  (superseded by repair 12 full-tree dispatch scan below).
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
- Repair 12 (2026-12-24): changed-dependents context is all
  deployable wp-content, including mu-plugins and every other
  wp-content root, at head and at base. Enabling changes fail even
  when they do not name the leak: flipping a guard
  ($enabled false to true, define(), config element, guard-function
  return true, added if (true)) that guards a hit or a leak call,
  and adding include/require of a file whose top level leaks
  (transitively through literal includes). Rollback
  workflow_dispatch is a full-tree secrecy scan of the exact ref
  (base == head in the gate, --full-tree in staging-deploy.yml),
  never an empty-diff pass: a clean rollback passes and a leaking
  ref fails. Legitimate pre-existing uses are allowlisted only for
  that full-tree scan, by exact path, sink, normalised sink-line
  hash and occurrence count, each with a documented reason in
  _FULL_TREE_ALLOWLIST; a new, duplicated or edited leaking line
  fails, and the allowlist never applies to a pull-request diff.
  Sinks include PHP backtick execution, constant() of a define()
  secret, insertAdjacentText, append, replaceChildren,
  document.writeln, location.assign, clipboard.writeText,
  console.warn/error/info and document.title. Registered callback
  returns are sinks: add_filter and add_shortcode returns are
  screen, register_rest_route callback returns are public
  response, for closure, named, method, variable-args and
  cross-file callbacks; permission_callback and returning only the
  filtered parameter or a retail value pass. JS class fields and
  constructor this.<field> carry taint to <object>.<field> sinks.
  Credential sources include HTTP_AUTHORIZATION and
  getallheaders()/apache_request_headers() Authorization;
  $wpdb->get_var() and friends selecting a sensitive column are
  sources, direct SQL mutating a balance (including
  meta_key='balance') is high risk, otp and ssn are sensitive, and
  api_key.php is high risk. A safe array_push/array_unshift element
  keeps its exact index: pushing retail then supplier cost, index
  0 passes and index 1 fails, same-file and cross-file. Each class
  has bad and safe fixtures through check(), and dependents,
  enabling and dispatch fixtures through main().
- Repair 13 (2026-12-25): DOM insertion sinks are the whole
  class (before, after, replaceWith, insertBefore,
  insertAdjacentElement, replaceChild, bracket-notation calls and
  the jQuery html/text/appendTo forms), every console method is a
  log sink (table, dir, group and the rest, dot and bracket form),
  and credential sources include the basic-auth and cookie
  server/header keys and a session-id cookie, while safe server
  keys, author names and boolean presence pass. A static-method
  string callback ('Class::method', namespaced, held in a
  variable, or passed to call_user_func) resolves to the method
  summary like the array form, for add_filter, add_shortcode and
  register_rest_route, same-file and cross-file. Enabling by
  deletion fails through main(): deleting a conditional early
  exit, an early return, a wrapping condition, a
  permission_callback, a disabling hook or a false assignment
  above a pre-existing leak, with no equivalent guard added back
  in that file, touches that leak even though no line was added
  and hit counts are unchanged; deleting a guard over retail
  only, deleting a comment, deleting guard and leak together,
  replacing the guard, and deleting a trailing return pass.
- Neutral-name residual: the gate keys on named signals. A secret
  renamed to a neutral field carries no signal and can pass, for
  example $r['amount'] decoded from JSON, and a money operation
  named settle(), transfer_funds() or grant_points() can classify
  standard. PASS is not proof against renamed fields or
  operations; independent reviewer and security review on the
  exact head remain the control for that residual. Fully dynamic
  dispatch/include targets with no literal name are the same
  residual.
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
