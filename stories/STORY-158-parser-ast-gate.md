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
  head reviewer and security PASS) on top of the
  forbidden-path sabotage behaviour, extended in repair4 so
  package.json, package-lock.json and .npmrc are forbidden
  paths checked before any install, and the label waives only
  forbidden-path there (money-path and unscanned here), never
  linter, assertion, test-threshold or contract weakening;
  float
  cast/floatval/parseFloat on cost or cents values and float
  literals into cents values fail (display formatting of a retail
  price string is the accepted existing pattern); statically
  provable sell-below-buy fails by net affine factor, so
  (cost * 0.1) * 2 and cost + discount (unproven sign) fail in
  PHP and JS, and only a net factor above 1 or cost plus a
  provably positive constant declassifies; every money UPDATE
  (balance, amount/available/reserved/funds cents, held cents,
  wallet, ledger, credits) in every function is judged in
  every run, changed list or not, and needs a dominating
  executed claim insert with an idempotency/claim key column
  gating it by a sound affected-rows check with a definite
  exit, a same-transaction claim with rollback guard, or an
  atomic transition to a different state. The word idempotent
  in a log insert, a same-status transition, a bare WHERE
  idempotency_key, a conditional exit after a failed claim, an
  unused claim method on another class, and a local or
  namespaced wp_die() impersonation never waive or excuse.
  No exemptions keyed on variable or function names; there is
  no suppression list.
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
  idempotency claim test is path- and version-sensitive but
  still an approximation: it does not prove the claim key
  matches the update, that the claim table has a unique key,
  that two branch conditions are correlated (a claim guarded
  by a condition the gate cannot relate to the money branch
  fails closed and the code must be restructured, as the
  booking claim was in repair5), or that a value arriving
  only at runtime carries the proof. Markup provenance is
  affine only: non-affine or function-returned cost-derived
  values are unknown and never declassify. The policy-approved label is a blanket
  waiver for its classes (forbidden-path, money-path,
  unscanned), not a per-file approval, and it is stale-label
  prone, mitigated in repair6: CI fails closed unless the
  latest policy-approved labeling event is at or after the
  head commit time (scripts/factory/label_freshness.py, run
  pre-install in both jobs), so a stale label from an earlier
  head no longer waives anything on a later push; exact-head
  reviewer and security verdicts remain the control.
  Self-modifying CI is the deeper residual: a pull request
  that edits the workflow or the sabotage suite runs its own
  edited checks, so the pre-install dependency gate only
  binds pull requests that do not rewrite the gate itself.
  Verified 2026-12-26 via gh: main is not branch-protected
  and no CODEOWNERS file exists, so closing that hole needs
  Sohail's repository-settings decision (branch protection
  and CODEOWNERS on workflow and factory paths); this story
  does not claim it.
  Runtime controls, independent review and security verdict
  on the exact head cover these; the gate proves only its
  fixtures.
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
  repair4 fixtures for every class below and the full-tree
  scan judging every function, clean including
  chilly_db_proof().
- CI: sabotage anti-gaming runs first, before any npm ci or
  composer install, so a package.json, package-lock.json or
  .npmrc change without the policy-approved label fails before
  anything is fetched from it; the label waives only
  forbidden-path there, and a re-added identical phpcs
  directive on an edited line is not a new weakening. Node
  pinned exact (setup-node v4.4.0 by SHA, Node 22.14.0),
  npm ci --omit=dev from the committed lockfile (gate parsers are
  runtime dependencies, Playwright stays dev), then the gate as a
  full scan of the repository with the changed-file list passed
  NUL-separated for money-path and unscanned-executable checks
  only; findings are never suppressed by the changed list. On
  push to main the policy-dependent rules are skipped (the label
  exists only on the pull request event) while secrecy, parse
  and idempotency checks run in full. local_ci runs
  npm ci --ignore-scripts --omit=dev unconditionally.
- Repair6 (2026-12-26, repair round 2 of max 2; reviewer
  and security FAIL on repair5 head 04feae8): SQL provenance
  updates on compound assignment and sprintf/template
  substitution with capped string sets, SQL comments are
  stripped outside literals so fake SET assignments in
  comments never waive, and SET NULL or self-assignment
  never proves an IS NULL transition; goto/label fails
  closed for claim and capability dominance, else-return
  dominance and break-2 do-while guards are recognised;
  claim proof follows object/container/reference identity
  (db alias second query, array(&$r) write, JS alias and
  array-alias mutation, Reflect.set), mb_parse_str
  invalidates, unknown calls invalidate argument proof,
  alias proof records only positive single-source forms
  ($ok || true and conditional overwrite prove nothing),
  uncalled by-reference closures and extract EXTR_SKIP no
  longer false-fail; markup constants are intervals judged
  on the worst case, JS push and object-alias mutation and
  PHP extract preserve affine provenance; the policy label
  is bound to the exact head by label_freshness.py and the
  preview artifact upload no longer adds a second failure
  cause when the pre-install gate blocks the job.
- Repair5 (2026-12-26, Sohail kept Story 158 on the main
  line; fresh reviewer and security FAIL on repair4 head
  3d00422; repair round 1 of at most 2 under the measured
  test): atomic-transition proof is over the WHERE boolean
  structure, so status pending OR always-true, tautologies,
  negations and alternate predicates fail unless every OR
  disjunct itself excludes the set value; claim proof is
  versioned, so overwriting the claim result or its alias,
  container or property writes, reference links, by-reference
  closure capture and parameters, extract, destructuring,
  increments and a second query overwriting affected rows
  all invalidate it, and only an unmodified dominating proof
  counts; claim dominance is path-sensitive, so a claim in
  the wrong branch, a claim before a loop gating money that
  repeats inside it, and a conditional helper exit never
  waive, while a fresh claim each iteration does; markup
  provenance is affine through intermediates, aliases,
  containers and destructuring, so cost hidden through a
  variable at a net factor at or below 1 never declassifies;
  a finally break or continue overriding a guard return no
  longer counts as an exit, and a break or continue guard
  dominates only the rest of its loop or switch body; the
  preview job runs the sabotage pre-install dependency gate
  before npm install, like the gates job. The booking final
  claim insert was hoisted unconditional so its guard
  dominates COMMIT on every path instead of sitting inside
  if ($writes_ok), which the gate correctly could not prove;
  a duplicate still rolls back and a failed writes_ok still
  rolls the claim back with the transaction.
- Repair4 (text review of repair3 head 5110539): CI
  idempotency is full, the changed-file early return is gone,
  so an untouched non-idempotent money function fails CI and
  the full scan is clean including chilly_db_proof(), which
  now also checks START TRANSACTION and COMMIT results and
  only counts debits_ok after a successful commit; markup is
  judged by net affine factor in PHP and JS, nested
  (cost * 0.1) * 2 and cost + discount fail; local, namespaced
  and use-function-aliased wp_die() and exit-like helpers are
  resolved by body and never count as exits unless every
  candidate definitely exits, and a conditional exit after a
  failed claim or capability check never dominates; claim
  inserts need an idempotency/claim key column shape, a log
  insert containing the word idempotent does not waive,
  same-status and bare WHERE idempotency_key updates do not
  waive, available_cents, reserved_cents, funds_cents and
  credits are money columns, and claim helpers are
  class-scoped with every candidate implementation required
  to claim; sabotage package files are forbidden paths in
  the pre-install step, the policy waiver is narrowed to
  forbidden-path, money-path and unscanned, and the blanket
  waiver, stale-label and self-modifying CI residuals are
  recorded above for Sohail's branch-protection decision.
- Repair3 (reviewer and security FAIL on c4d027e): callback
  identity through ternary, match and logical forms, container
  push and dynamic-key callbacks, returned containers,
  namespace and CommonJS imports, method first-class
  callables and bind, trait aliases, magic methods, console
  destructuring and tagged templates, current_user_can
  impersonation, strict markup, idempotency waiver rejection
  (short-circuit, ternary, empty helper, SELECT and
  unconditional update), money update forms (prepare, wpdb
  update and replace, top level, duplicate-key, comment and
  WITH prefixes), dynamic getter keys, JS navigation sinks,
  default-deny unscanned files, push-to-main policy flag, and
  chilly_db_proof() claiming each debit inside its transaction
  instead of being waived by name.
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
  policy-approved, .PHP/.php5 are parsed as PHP; a full scan
  judges idempotency in every function, and local_ci
  reinstalls gate dependencies from the lockfile
  unconditionally instead of trusting stale node_modules;
  safe guard form if(cap){}else{return;} passes. The
  chilly_db_proof() finding this repair first reported was
  fixed in repair3 and hardened in repair4, above; the full
  scan is clean and changed-list CI judges every function.
- Repair1 (reviewer and security FAIL on 3a1245a): whole
  credential superglobals and aliases, admin-capability allowlist
  only (read never excuses) with else/ternary/call-site guard
  forms, branch-join union, closures/callbacks/IIFE/hook and
  array/Promise/timer callback summaries, sink-function callbacks,
  fixpoint to convergence or fail, collision union summaries,
  namespaces, globals, JS import/export, broader sinks and
  sources, static/property storage, destructuring, extract,
  out-parameters, float-into-cents and sell-below-buy arithmetic,
  and idempotency judged by an actual claim pattern in every
  balance-UPDATE function in every run (pre-existing
  proof/demo functions are judged like any other, not
  silently waived). This story touches scripts/factory and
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
- PICK: owner merges and deploys test2 only after Story 157
  and exact-head PASS verdicts, else repair, next, park or discard.
