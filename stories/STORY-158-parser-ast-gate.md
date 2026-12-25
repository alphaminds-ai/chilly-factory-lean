# Story 158: parser/AST money and secrecy gate

Fresh story for issue 239, replacing dead-lettered Story 140
(PR 221, repair13 head c7762e9, reviewer and security FAIL, closed
unmerged; branch agent/story140-ci-money-secrecy-gate preserved as
fixture source only, regex approach not resurrected). Story 157 is
reserved for order booking and merges first; this story does not
merge, deploy or apply any policy label itself. Sohail approved
2026-12-25 08:59 Asia/Dubai: process clone, run tests/git, dry-run
test2 only, live parked, no real payment, provisioning, payout,
refund or supplier order. No supplier cost or key value anywhere.

## Contract
- Real parsers, pinned exact in package.json and package-lock.json,
  installed in CI with npm ci --ignore-scripts: php-parser 3.7.0
  (BSD-3-Clause) for PHP, acorn 8.19.2 (MIT) plus acorn-jsx
  5.3.2 (MIT) for JavaScript/JSX. No
  paid service, no secrets. Existing tooling checked first: the
  repo had no PHP or JS parser dependency (composer: phpcs, WPCS,
  phpunit, phpstan; npm: playwright only), so these two free
  parsers are the new dependency. A file that fails to parse fails
  the gate; unknown is never PASS.
- Taint tracking over the AST, intra-file and cross-file: function
  and method summaries (parameter to sink, parameter to return,
  source to return) are computed to a fixpoint over every scanned
  file, PHP top-level variables and variable-held callbacks are
  shared across files, and findings are reported for changed files
  in CI (full wp-content scan locally and in tests).
- Sources: supplier cost/price, wholesale and buy price fields,
  supplier API key and secret, activation code/secret and LPA,
  credential material including every $_COOKIE access (PHPSESSID,
  wordpress_logged_in_*), $_SERVER php_auth/http_cookie/
  authorization, session_id, sensitive get_option/getenv names,
  personal user_email/user_pass, document.cookie and sensitive
  web-storage keys.
- Sinks: echo/print/printf/var_dump/print_r, error_log/syslog and
  logger methods, wp_mail, wp_send_json family, WP_REST_Response,
  header, die/exit output, every console.* method including
  bracket form, DOM insertion (innerHTML, outerHTML, textContent,
  innerText, insertAdjacentHTML, document.write, jQuery html/
  append/prepend/text/after/before/replaceWith including bracket
  forms) and alert.
- Alias resolution: console alias and destructured console
  methods, destructuring of tainted objects, concatenation and
  interpolation including bareword array interpolation,
  assignment inside comparison operands, string callbacks
  'Class::method', concatenated 'C' . '::cb', variable-held and
  array callables, closures, per-key array taint.
- Guard dominance: a sink is excused only by a capability guard
  that dominates it on every path, either an enclosing positive
  current_user_can branch or a preceding negated capability check
  with exit/return/throw/wp_die in the same block. Deleting the
  exit guard or adding a mere name-sharing condition fails
  (enabling-by-deletion fixture). Comparisons and boolean results
  and one-way hashes do not carry taint; escaping does not
  declassify. Safe fixtures pass: $('#x').html('hello'),
  $(el).html(plan.retail_price), retail price display,
  doubly-parenthesised comparison with a call, non-sensitive
  double-quoted literal comparison, dominating capability guard.
- Money rules carried over, no check weakened: money, supplier,
  schema, wallet, ledger, payout, refund, checkout, provisioning
  and payment path changes need the policy-approved label (exact
  head reviewer and security PASS) on top of the existing
  forbidden-path sabotage behaviour, which is untouched; float
  cast/floatval/parseFloat on cost or cents values and float
  literals into cents values fail (display formatting of a retail
  price string is the accepted existing pattern); statically
  provable sell-below-buy fails (price = cost times a factor
  below 1, literal sell below literal cost); a credit, debit,
  payout or refund function that executes a balance UPDATE with
  no idempotency key in the function fails. No exemptions keyed
  on variable or function names; there is no suppression list.
- Residual risk, stated plainly: this is static analysis, not a
  secrecy proof. Sources are recognised by sensitive names and
  credential superglobals, so a value renamed to a neutral name
  before entering analysed code, or arriving only at runtime, is
  invisible. Blind spots: eval, variable-variables, reflection,
  dynamic calls with runtime-built names, serialised or encoded
  payloads, file_put_contents and fetch/XHR egress, hook callback
  parameter values, SQL-string builders judged only at their
  executing call site, an HTTP response that echoes a secret back
  (responses are treated as fresh data), a literal-regex match
  whose captures are literal alternations (treated as constrained),
  TypeScript/Python/shell/server-config and other unparseable
  files (changed ones fail unscanned unless policy-approved
  inspection, they are not parsed), and identity tracking that
  unions possible callbacks, classes and container entries rather
  than proving exact runtime identity (safe-direction
  over-approximation, some false positives possible). The
  idempotency claim test is a dominance approximation: it does
  not prove the claim key matches the update, that the claim
  table has a unique key, or that every path through a helper
  honours the guard. Runtime controls, independent review and
  security verdict on the exact head cover these; the gate proves
  only its fixtures.
- Follow-up slices, not claimed here: file and network egress
  sinks, hook-callback parameter taint, encoded-payload tracking,
  and a nikic/php-parser cross-check if a PHP runtime gate is
  wanted beside this Node gate.

## Evidence
- Unit: tests/test_story158_parser_gate.py in tests/run.py, bad
  and safe fixtures for every repair13 class (enabling-by-deletion,
  cookie echo, console alias, concatenated callback, cross-file
  variable callback) and every earlier class (bareword
  interpolation, assignment-in-comparison cross-file,
  doubly-parenthesised comparison, non-sensitive literal), plus
  the full-tree scan judging every function (one known
  pre-existing proof finding, above).
- CI: Node pinned exact (setup-node v4.4.0 by SHA, Node 22.14.0),
  npm ci --omit=dev from the committed lockfile (gate parsers are
  runtime dependencies, Playwright stays dev), then the gate as a
  full scan of the repository with the changed-file list passed
  NUL-separated for money-path and unscanned-executable checks
  only; findings are never suppressed by the changed list. On
  push to main the policy-dependent rules are skipped (the label
  exists only on the pull request event) while secrecy, parse
  and idempotency checks run in full. local_ci runs
  npm ci --ignore-scripts --omit=dev unconditionally.
- Repair2 (reviewer and security FAIL on 5f50e34): branch joins
  for short-circuit and switch in PHP and JS; callback and class
  identity union at joins; container closures (PHP/JS array and
  object), JS exported and default-exported callbacks, PHP and JS
  generators, namespace use-function aliases; closure captures of
  parameters, by-reference reassignment, returned closures and JS
  equivalents; anonymous class, trait, constructor, JS object
  method, JS constructor and getter; JS container mutation (push,
  property/index assignment, Object.assign including DOM
  properties); sources get_post_meta and other meta/option/
  transient getters, $GLOBALS credential superglobals,
  filter_input, getallheaders, window/document aliases,
  vendor_price, billing_email, qr_code, AUTH_SALT,
  SECURE_AUTH_KEY, authorization server keys, getenv DB_PASS,
  preg_match/parse_str out-parameters, compact; sinks
  window.console alias, destructured console assignment,
  console method call/apply, PHP first-class callables,
  register_shutdown_function, wp_redirect, location
  replace/assign and window.location assignment; money literal
  sell-below-buy variables and cents array keys, idempotency
  requiring a dominating executed claim (string literal, dead
  if(false) and merely conditional claims do not waive),
  concatenated SQL, wallet amount_cents updates; changed
  .ts/.tsx/.py/.sh/.htaccess/.npmrc fail unscanned unless
  policy-approved, .PHP/.php5 are parsed as PHP; a full scan with
  no changed list judges idempotency in every function, and
  local_ci verifies installed gate dependency versions against
  package.json and the lockfile, running npm ci on mismatch
  instead of trusting stale node_modules; safe guard form
  if(cap){}else{return;} passes. Full scan of the current tree
  (57 files parsed) finds exactly one pre-existing
  non-idempotent-money finding, chilly_db_proof() in
  example-hello-v2.php, which debits before any idempotency
  claim; it is not waived by name, local_ci therefore reports
  that finding until a separate money-path story fixes the proof
  function; changed-list CI judges idempotency in touched files
  (secrecy findings are always full-scan).
- Repair1 (reviewer and security FAIL on 3a1245a): whole
  credential superglobals and aliases, admin-capability allowlist
  only (read never excuses) with else/ternary/call-site guard
  forms, branch-join union, closures/callbacks/IIFE/hook and
  array/Promise/timer callback summaries, sink-function callbacks,
  fixpoint to convergence or fail, collision union summaries,
  namespaces, globals, JS import/export, broader sinks and
  sources, static/property storage, destructuring, extract,
  out-parameters, float-into-cents and sell-below-buy arithmetic,
  and idempotency judged by an actual claim pattern in any
  balance-UPDATE function whose file is touched (pre-existing
  proof/demo functions are judged when touched, not silently
  waived). This story touches scripts/factory and
  .github/workflows, so the existing sabotage forbidden-path
  check needs the policy-approved label from the coordinator
  after reviewer and security PASS on the exact head; the builder
  does not apply it, merge or deploy. Test2 only after merge,
  live parked, dry-run ON.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 158.
Story ask: does Story 158 add a parser/AST money and secrecy gate
that fails every repair13 and earlier leak fixture and passes the
safe fixtures at exact head, dry-run only, without weakening any
existing check?
- ASK: each gate names question, who, Story 158, head.
- CHECK: CI, reviewer, security, fixture evidence exact head,
  stale or unknown never PASS.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, fixture results, no secrets.
- PICK: coordinator merges and deploys test2 only after Story 157
  and exact-head PASS verdicts, else repair, next, park or discard.
