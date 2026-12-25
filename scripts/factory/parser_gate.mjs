#!/usr/bin/env node
// Story 158 (issue 239, Story 140 replacement): parser/AST money and
// secrecy gate. Real parsers only: php-parser (BSD-3-Clause, pinned in
// package.json) for PHP and acorn (MIT, pinned) for JavaScript. No
// regex taint tracking: sources, propagation, aliases, callbacks and
// guard dominance are decided on the AST. A file that fails to parse
// fails the gate; unknown is never PASS.
//
// Honest limits (see stories/STORY-158-parser-ast-gate.md): this is
// static analysis, not a secrecy proof. Sources are recognised by
// sensitive field/variable/option names and credential superglobals,
// so a value renamed to a neutral name before it enters analysed code
// is invisible; dynamic calls, eval, variable-variables, reflection,
// serialised payloads and runtime-only data are blind spots covered
// by review, security verdict and runtime controls, not by this gate.
//
// Usage:
//   node scripts/factory/parser_gate.mjs [--policy-approved]
//        [--changed a.php,b.js] [paths...]
// Paths default to wp-content. All scanned files are parsed and used
// for cross-file function/callback summaries; findings are reported
// for every scanned file, or only for --changed files when given
// (parse failures are always reported). Exit 1 on any finding.
import { readFileSync, readdirSync, statSync } from "node:fs";
import { join, extname, relative } from "node:path";
import * as acorn from "acorn";
import PhpParser from "php-parser";

const args = process.argv.slice(2);
const policyApproved = args.includes("--policy-approved");
let changed = null;
const roots = [];
for (let i = 0; i < args.length; i++) {
  if (args[i] === "--changed") changed = new Set((args[++i] || "").split(",").filter(Boolean));
  else if (args[i] !== "--policy-approved") roots.push(args[i]);
}
if (!roots.length) roots.push("wp-content");

const findings = [];
const report = (file, line, rule, detail) =>
  findings.push({ file, line: line || 1, rule, detail });

// ---------- sensitive source names ----------
// Normalised (camelCase split, lower, separators dropped) substring
// match. This names sources only; there are no name-keyed exemptions.
const SENSITIVE = [
  "suppliercost", "supplierprice", "costprice", "wholesale", "buyprice",
  "purchaseprice", "apikey", "secret", "password", "passwd", "userpass",
  "accesstoken", "authtoken", "bearertoken", "privatekey",
  "activationcode", "activationsecret", "phpsessid",
  "wordpressloggedin", "sessionid", "credential", "csrftoken",
  "useremail", "lpa",
];
const norm = (s) =>
  String(s).replace(/([a-z0-9])([A-Z])/g, "$1_$2").toLowerCase().replace(/[^a-z0-9]/g, "");
const isSensitiveName = (s) => {
  if (!s) return false;
  const n = norm(s);
  return SENSITIVE.some((k) => (k === "lpa" ? n === "lpa" || n.endsWith("lpa") : n.includes(k)));
};
const MONEY_NAME = /(price|cost|cents|amount|balance|wallet|ledger|payout|refund)/i;
const MONEY_PATH = /(wallet|ledger|payout|refund|checkout|provision|supplier|schema|migration|payment)/i;

// Taint is a Set of labels: "src" for a real source, "p0","p1",...
// for symbolic parameters while building a function summary.
const SRC = new Set(["src"]);
const union = (...sets) => new Set(sets.flatMap((s) => [...(s || [])]));
const line = (node) => node?.loc?.start?.line || 1;

// ---------- collect + parse ----------
function collect(path, out) {
  const st = statSync(path);
  if (st.isDirectory()) {
    for (const e of readdirSync(path).sort()) {
      if (e === "node_modules" || e === "vendor") continue;
      collect(join(path, e), out);
    }
  } else if ([".php", ".js", ".mjs"].includes(extname(path))) out.push(path);
}
const files = [];
for (const r of roots) collect(r, files);

const phpEngine = new PhpParser.Engine({
  parser: { php7: true, debug: false, extractDoc: false },
  ast: { withPositions: true },
});
const parsed = []; // {file, lang, ast}
for (const file of files) {
  const code = readFileSync(file, "utf8");
  try {
    if (extname(file) === ".php") {
      parsed.push({ file, lang: "php", ast: phpEngine.parseCode(code, file) });
    } else {
      parsed.push({
        file, lang: "js",
        ast: acorn.parse(code, { ecmaVersion: "latest", sourceType: "module", locations: true }),
      });
    }
  } catch (e) {
    report(file, e.lineNumber || e.loc?.line, "parse-failure",
      `file does not parse, gate fails closed: ${String(e.message).split("\n")[0]}`);
  }
}
const inScope = (file) =>
  !changed || changed.has(file) || changed.has(relative(".", file));

// ---------- function index (cross-file) ----------
// key -> {params:[names], body, file, lang, node}
const functions = new Map();
const summaries = new Map(); // key -> {returns:Set, sinkParams:Set, sinkSource:bool}
function registerFunction(key, fn) {
  if (!functions.has(key)) functions.set(key, fn);
}
function walkPhp(node, fn) {
  if (!node || typeof node !== "object") return;
  fn(node);
  for (const v of Object.values(node)) {
    if (Array.isArray(v)) v.forEach((c) => walkPhp(c, fn));
    else if (v && typeof v === "object" && v.kind) walkPhp(v, fn);
  }
}
function walkJs(node, fn) {
  if (!node || typeof node !== "object" || !node.type) return;
  fn(node);
  for (const v of Object.values(node)) {
    if (Array.isArray(v)) v.forEach((c) => walkJs(c, fn));
    else if (v && typeof v === "object" && v.type) walkJs(v, fn);
  }
}
for (const { file, lang, ast } of parsed) {
  if (lang === "php") {
    walkPhp(ast, (n) => {
      if (n.kind === "function" && n.name?.name)
        registerFunction("php:" + n.name.name.toLowerCase(),
          { params: n.arguments.map((a) => a.name?.name), body: n.body, file, lang, node: n });
      if (n.kind === "class" && n.name?.name)
        for (const m of n.body || [])
          if (m.kind === "method" && m.name?.name) {
            const fn = { params: m.arguments.map((a) => a.name?.name), body: m.body, file, lang, node: m };
            registerFunction(`php:${n.name.name.toLowerCase()}::${m.name.name.toLowerCase()}`, fn);
            registerFunction("phpmethod:" + m.name.name.toLowerCase(), fn);
          }
    });
  } else {
    walkJs(ast, (n) => {
      if (n.type === "FunctionDeclaration" && n.id)
        registerFunction("js:" + n.id.name,
          { params: n.params.map((p) => p.name), body: n.body, file, lang, node: n });
      if (n.type === "MethodDefinition" && n.key?.name)
        registerFunction("jsmethod:" + n.key.name,
          { params: n.value.params.map((p) => p.name), body: n.value.body, file, lang, node: n.value });
    });
  }
}

// ---------- shared sink / summary plumbing ----------
// ctx: {file, env:Map, keyEnv:Map, cbEnv:Map, guarded, summary|null,
//       returns:Set, reportHere:bool}
function sink(ctx, node, taint, what) {
  if (!taint.size || ctx.guarded) return;
  if (ctx.summary) {
    for (const t of taint) {
      if (t === "src") ctx.summary.sinkSource = true;
      else ctx.summary.sinkParams.add(Number(t.slice(1)));
    }
  }
  if (taint.has("src") && ctx.reportHere)
    report(ctx.file, line(node), "secrecy-leak", `sensitive value reaches ${what}`);
}
function callSummary(ctx, node, key, argTaints, what) {
  const s = summaries.get(key);
  if (!s) return null;
  for (const i of s.sinkParams)
    if (argTaints[i]?.size) sink(ctx, node, argTaints[i], `${what} (parameter ${i + 1} is sunk inside the callee)`);
  let out = new Set();
  for (const t of s.returns) {
    if (t === "src") out.add("src");
    else out = union(out, argTaints[Number(t.slice(1))] || []);
  }
  return out;
}
const constStringPhp = (n) => {
  if (!n) return null;
  if (n.kind === "string") return n.value;
  if (n.kind === "bin" && n.type === ".") {
    const a = constStringPhp(n.left), b = constStringPhp(n.right);
    return a !== null && b !== null ? a + b : null;
  }
  if (n.kind === "encapsed" && n.value.every((p) => p.expression?.kind === "string"))
    return n.value.map((p) => p.expression.value).join("");
  return null;
};
const constStringJs = (n) => {
  if (!n) return null;
  if (n.type === "Literal" && typeof n.value === "string") return n.value;
  if (n.type === "BinaryExpression" && n.operator === "+") {
    const a = constStringJs(n.left), b = constStringJs(n.right);
    return a !== null && b !== null ? a + b : null;
  }
  if (n.type === "TemplateLiteral" && !n.expressions.length) return n.quasis[0].value.cooked;
  return null;
};
// Resolve a PHP callback expression to a function-index key.
// Handles 'func', 'Class::method', 'C' . '::cb' concatenation,
// variable-held callbacks and [Class, 'method'] / [$obj, 'method'].
function resolvePhpCallback(ctx, n) {
  if (!n) return null;
  if (n.kind === "variable" && typeof n.name === "string")
    return ctx.cbEnv.get(n.name) || globalCb.get(n.name) || null;
  if (n.kind === "array") {
    const items = n.items.filter(Boolean);
    if (items.length === 2) {
      const method = constStringPhp(items[1].value);
      const cls = items[0].value;
      if (method && cls.kind === "string")
        return `php:${cls.value.toLowerCase()}::${method.toLowerCase()}`;
      if (method) return "phpmethod:" + method.toLowerCase();
    }
    return null;
  }
  const s = constStringPhp(n);
  if (s) {
    if (s.includes("::")) {
      const [c, m] = s.split("::");
      return `php:${c.toLowerCase()}::${m.toLowerCase()}`;
    }
    return "php:" + s.toLowerCase();
  }
  return null;
}
const globalEnv = new Map(); // PHP top-level vars, shared cross-file
const globalCb = new Map();

// ---------- PHP analysis ----------
const PHP_SINK_FUNCS = new Set([
  "printf", "vprintf", "error_log", "syslog", "wp_mail",
  "wp_send_json", "wp_send_json_success", "wp_send_json_error",
  "wp_die", "header", "trigger_error",
]);
const PHP_BOOL_FUNCS = new Set([
  "isset", "empty", "is_array", "is_string", "is_int", "is_numeric",
  "is_bool", "is_null", "is_object", "in_array", "array_key_exists",
  "strlen", "count", "current_user_can", "hash", "hash_hmac", "md5",
  "sha1", "password_hash", "password_verify", "hash_equals",
]);
function phpVarTaint(ctx, name) {
  if (ctx.env.has(name)) return ctx.env.get(name);
  if (globalEnv.has(name)) return globalEnv.get(name);
  if (isSensitiveName(name)) return SRC;
  return new Set();
}
function phpEval(ctx, n) {
  if (!n || typeof n !== "object") return new Set();
  switch (n.kind) {
    case "variable": {
      if (typeof n.name !== "string") return phpEval(ctx, n.name); // $$var: blind spot, eval inner
      if (["_COOKIE", "_SERVER", "_GET", "_POST", "_REQUEST", "_FILES"].includes(n.name))
        return new Set(); // judged at offsetlookup
      return phpVarTaint(ctx, n.name);
    }
    case "offsetlookup": {
      const what = n.what;
      const key = n.offset?.kind === "string" ? n.offset.value
        : n.offset?.kind === "identifier" ? n.offset.name : null;
      if (what.kind === "variable" && what.name === "_COOKIE") return SRC; // PHPSESSID, wordpress_logged_in_*, any cookie
      if (what.kind === "variable" && what.name === "_SERVER" && key &&
          /^(php_auth|http_cookie|http_authorization)/i.test(key)) return SRC;
      if (key && isSensitiveName(key)) return SRC;
      if (what.kind === "variable" && typeof what.name === "string" && key) {
        const kt = ctx.keyEnv.get(what.name + "\0" + key);
        if (kt) return kt;
      }
      return union(phpEval(ctx, what), n.offset ? phpEval(ctx, n.offset) : []);
    }
    case "propertylookup": case "nullsafepropertylookup": {
      const name = n.offset?.name || constStringPhp(n.offset);
      if (name && isSensitiveName(name)) return SRC;
      return phpEval(ctx, n.what);
    }
    case "staticlookup": {
      const name = n.offset?.name;
      if (name && isSensitiveName(name)) return SRC;
      return new Set();
    }
    case "constant": case "name":
      return isSensitiveName(n.name) ? SRC : new Set();
    case "string": case "number": case "boolean": case "nullkeyword":
      return new Set();
    case "encapsed":
      return union(...n.value.map((p) => phpEval(ctx, p.expression)));
    case "bin": {
      const l = phpEval(ctx, n.left), r = phpEval(ctx, n.right);
      if (["==", "===", "!=", "!==", "<", ">", "<=", ">=", "<=>",
           "&&", "||", "and", "or", "xor", "instanceof"].includes(n.type))
        return new Set(); // boolean result; operand side effects already applied
      return union(l, r); // concat, arithmetic, ?? keep taint
    }
    case "unary": {
      const t = phpEval(ctx, n.what);
      return n.type === "!" ? new Set() : t;
    }
    case "cast": {
      const t = phpEval(ctx, n.expr);
      // Display formatting (number_format((float) $price)) is the
      // accepted pattern; flag float only for cents/cost values,
      // where float storage/arithmetic corrupts integer money.
      if ((n.type === "float" || n.type === "double") &&
          (t.has("src") || /cents/i.test(JSON.stringify(n.expr).slice(0, 200))))
        if (ctx.reportHere)
          report(ctx.file, line(n), "float-money", "float cast on a money value; use integer cents");
      return n.type === "bool" || n.type === "boolean" ? new Set() : t;
    }
    case "retif": // ternary
      phpEval(ctx, n.test);
      return union(n.trueExpr ? phpEval(ctx, n.trueExpr) : phpEval(ctx, n.test),
                   phpEval(ctx, n.falseExpr));
    case "assign": return phpAssign(ctx, n);
    case "array": {
      let t = new Set();
      for (const item of n.items.filter(Boolean)) {
        t = union(t, phpEval(ctx, item.value));
        if (item.key) phpEval(ctx, item.key);
      }
      moneyArrayCheck(ctx, n, "php");
      return t;
    }
    case "new": {
      const argTaints = (n.arguments || []).map((a) => phpEval(ctx, a));
      const cls = n.what?.name || "";
      if (/WP_REST_Response|WP_Error/.test(cls))
        argTaints.forEach((t) => sink(ctx, n, t, "REST response body"));
      return union(...argTaints);
    }
    case "call": return phpCall(ctx, n);
    case "closure": case "arrowfunc": {
      const key = "closure:" + ctx.file + ":" + line(n) + ":" + (n.loc?.start?.column || 0);
      if (!functions.has(key))
        registerFunction(key, {
          params: n.arguments.map((a) => a.name?.name),
          body: n.kind === "arrowfunc" ? { kind: "return", expr: n.body } : n.body,
          file: ctx.file, lang: "php", node: n,
        });
      ctx.lastClosure = key;
      return new Set();
    }
    case "print": {
      sink(ctx, n, phpEval(ctx, n.expression), "print output");
      return new Set();
    }
    case "exit": case "die": {
      if (n.expression) sink(ctx, n, phpEval(ctx, n.expression), "exit/die output");
      return new Set();
    }
    case "isset": case "empty":
      (n.variables || []).forEach((v) => phpEval(ctx, v));
      return new Set();
    default: {
      let t = new Set();
      for (const v of Object.values(n)) {
        if (Array.isArray(v)) v.forEach((c) => { if (c?.kind) t = union(t, phpEval(ctx, c)); });
        else if (v && typeof v === "object" && v.kind) t = union(t, phpEval(ctx, v));
      }
      return t;
    }
  }
}
function phpAssign(ctx, n) {
  const right = phpEval(ctx, n.right);
  const left = n.left;
  const cb = resolvePhpCallback(ctx, n.right) || ctx.lastClosure;
  ctx.lastClosure = null;
  if (left.kind === "variable" && typeof left.name === "string") {
    const t = n.operator === "=" ? right : union(phpVarTaint(ctx, left.name), right);
    ctx.env.set(left.name, t);
    if (ctx.topLevel) { globalEnv.set(left.name, t); }
    if (cb) { ctx.cbEnv.set(left.name, cb); if (ctx.topLevel) globalCb.set(left.name, cb); }
    if (n.right.kind === "array") // per-key taint for $a['retail'] precision
      for (const item of n.right.items.filter(Boolean)) {
        const k = item.key?.kind === "string" ? item.key.value : null;
        if (k) ctx.keyEnv.set(left.name + "\0" + k, phpEval(ctx, item.value));
      }
    moneyAssignCheck(ctx, left.name, n.right, right);
  } else if (left.kind === "offsetlookup" || left.kind === "propertylookup") {
    const name = left.offset?.name || constStringPhp(left.offset);
    if (left.what?.kind === "variable" && typeof left.what.name === "string" && name)
      ctx.keyEnv.set(left.what.name + "\0" + name, right);
    if (left.what?.kind === "variable" && typeof left.what.name === "string")
      ctx.env.set(left.what.name, union(phpVarTaint(ctx, left.what.name), right));
    phpEval(ctx, left.what);
  } else if (left.kind === "list" || left.kind === "array") {
    for (const item of (left.items || []).filter(Boolean)) {
      const v = item.value || item;
      if (v.kind === "variable" && typeof v.name === "string") ctx.env.set(v.name, right);
    }
  }
  return right;
}
function phpCall(ctx, n) {
  const what = n.what;
  const args = n.arguments || [];
  // Method / static call.
  if (what.kind === "propertylookup" || what.kind === "nullsafepropertylookup" ||
      what.kind === "staticlookup") {
    const method = (what.offset?.name || constStringPhp(what.offset) || "").toLowerCase();
    const objTaint = what.kind === "staticlookup" ? new Set() : phpEval(ctx, what.what);
    const argTaints = args.map((a) => phpEval(ctx, a));
    if (["log", "debug", "info", "warn", "warning", "error", "critical",
         "send_json", "json", "send"].includes(method))
      argTaints.forEach((t) => sink(ctx, n, t, `->${method}() output/log/response`));
    const cls = what.what?.name?.toLowerCase();
    const key = cls && functions.has(`php:${cls}::${method}`)
      ? `php:${cls}::${method}` : "phpmethod:" + method;
    const viaSummary = callSummary(ctx, n, key, argTaints, `${method}()`);
    if (viaSummary) return viaSummary;
    if (isSensitiveName(method)) return SRC;
    return union(objTaint, ...argTaints);
  }
  // Variable function: $cb(...) where $cb held a callback string.
  if (what.kind === "variable" && typeof what.name === "string") {
    const argTaints = args.map((a) => phpEval(ctx, a));
    const key = resolvePhpCallback(ctx, what);
    if (key) {
      const via = callSummary(ctx, n, key, argTaints, "variable-held callback");
      if (via) return via;
    }
    return union(phpVarTaint(ctx, what.name), ...argTaints);
  }
  const name = (what.name || "").toLowerCase().replace(/^\\/, "");
  const argTaints = args.map((a) => phpEval(ctx, a));
  if (name === "call_user_func" || name === "call_user_func_array") {
    const key = resolvePhpCallback(ctx, args[0]);
    const rest = name === "call_user_func_array" && args[1]?.kind === "array"
      ? args[1].items.filter(Boolean).map((i) => phpEval(ctx, i.value))
      : argTaints.slice(1);
    if (key) {
      const via = callSummary(ctx, n, key, rest, "callback");
      if (via) return via;
    }
    return union(...rest);
  }
  if (PHP_SINK_FUNCS.has(name) || /(^|_)(log|debug|trace)(_|$)/.test(name))
    argTaints.forEach((t) => sink(ctx, n, t, `${name}() output/log/email/response`));
  if (name === "print_r" || name === "var_dump") {
    const returnsString = args[1]?.kind === "boolean" && args[1].value === true;
    if (!returnsString) argTaints.forEach((t) => sink(ctx, n, t, `${name}() output`));
    return union(...argTaints);
  }
  if (name === "session_id" || name === "wp_get_session_token") return SRC;
  if ((name === "get_option" || name === "getenv" || name === "constant") &&
      isSensitiveName(constStringPhp(args[0]))) return SRC;
  if (name === "floatval" || name === "doubleval") {
    if (ctx.reportHere && (argTaints[0]?.has("src") || /cents/i.test(JSON.stringify(args[0]).slice(0, 200))))
      report(ctx.file, line(n), "float-money", `${name}() on a money value; use integer cents`);
    return argTaints[0] || new Set();
  }
  const via = callSummary(ctx, n, "php:" + name, argTaints, `${name}()`);
  if (via) return via;
  if (PHP_BOOL_FUNCS.has(name)) return new Set();
  // An HTTP response is fresh data from the configured endpoint, not
  // the request credential; a server echoing the secret back is a
  // documented blind spot for review/runtime controls.
  if (/^wp_remote_(get|post|request|retrieve_)/.test(name) ||
      name === "curl_exec") return new Set();
  if (isSensitiveName(name)) return SRC;
  return union(...argTaints); // unknown call: taint flows through
}
// Capability guard shapes. Positive: current_user_can(...) possibly
// AND-combined. Negated: !current_user_can(...), === false, == false.
function capPolarity(n) {
  if (!n) return null;
  if (n.kind === "unary" && n.type === "!") {
    const p = capPolarity(n.what);
    return p === "pos" ? "neg" : p === "neg" ? "pos" : null;
  }
  if (n.kind === "bin" && n.type === "&&") {
    const a = capPolarity(n.left), b = capPolarity(n.right);
    return (a === "pos" || b === "pos") && a !== "neg" && b !== "neg" ? "pos" : null;
  }
  if (n.kind === "bin" && (n.type === "===" || n.type === "==") &&
      ((n.right.kind === "boolean" && n.right.value === false) ||
       (n.left.kind === "boolean" && n.left.value === false))) {
    const p = capPolarity(n.right.kind === "boolean" ? n.left : n.right);
    return p === "pos" ? "neg" : p === "neg" ? "pos" : null;
  }
  if (n.kind === "call" && (n.what.name || "").toLowerCase() === "current_user_can")
    return "pos";
  return null;
}
const isExitStmt = (n) =>
  Array.isArray(n) ? n.some(isExitStmt)
  : n && (n.kind === "exit" || n.kind === "die" || n.kind === "return" ||
        n.kind === "throw" ||
        (n.kind === "expressionstatement" &&
         (n.expression?.kind === "exit" || n.expression?.kind === "die" ||
          (n.expression?.kind === "call" &&
          ["wp_die", "exit", "die"].includes((n.expression.what.name || "").toLowerCase())))) ||
        (n.kind === "block" && (n.children || []).some(isExitStmt)));
function phpBlock(ctx, stmts) {
  let guarded = ctx.guarded;
  for (const s of stmts || []) {
    phpStmt({ ...ctx, guarded }, s);
    // Dominating exit guard: if (!cap) { exit/return/... } guards the
    // rest of this block on every path. A mere name-sharing condition
    // without capability + exit does not (enabling-by-deletion fails).
    if (s.kind === "if" && capPolarity(s.test) === "neg" && isExitStmt(s.body) && !s.alternate)
      guarded = true;
  }
}
function phpStmt(ctx, n) {
  if (Array.isArray(n)) { phpBlock(ctx, n); return; }
  if (!n || typeof n !== "object") return;
  switch (n.kind) {
    case "program": case "block": phpBlock(ctx, n.children); return;
    case "expressionstatement": phpEval(ctx, n.expression); return;
    case "echo":
      n.expressions.forEach((e) => sink(ctx, n, phpEval(ctx, e), "echo/public response"));
      return;
    case "if": {
      phpEval(ctx, n.test);
      phpStmt({ ...ctx, guarded: ctx.guarded || capPolarity(n.test) === "pos" }, n.body);
      if (n.alternate) phpStmt(ctx, n.alternate);
      return;
    }
    case "return":
      if (n.expr) for (const t of phpEval(ctx, n.expr)) ctx.returns.add(t);
      return;
    case "foreach": {
      const t = phpEval(ctx, n.source);
      if (n.value?.kind === "variable") ctx.env.set(n.value.name, t);
      if (n.key?.kind === "variable") ctx.env.set(n.key.name, t);
      phpStmt(ctx, n.body);
      return;
    }
    case "while": case "do": case "for": case "switch": case "try": {
      for (const v of Object.values(n)) {
        if (Array.isArray(v)) v.forEach((c) => { if (c?.kind) phpStmt(ctx, c); });
        else if (v && typeof v === "object" && v.kind && v.kind !== "variable") phpStmt(ctx, v);
      }
      return;
    }
    case "function": case "class": case "method": case "interface":
    case "trait": case "enum": case "declare": case "namespace":
      if (n.children) phpBlock(ctx, n.children);
      return; // bodies analysed via summaries
    case "global":
      (n.items || []).forEach((i) => { if (i.name) ctx.env.set(i.name, phpVarTaint(ctx, i.name)); });
      return;
    default:
      for (const v of Object.values(n)) {
        if (Array.isArray(v)) v.forEach((c) => { if (c?.kind) phpStmt(ctx, c); });
        else if (v && typeof v === "object" && v.kind) phpStmt(ctx, v);
      }
  }
}

// ---------- JS analysis ----------
const JS_DOM_SINKS = new Set(["html", "append", "prepend", "text", "after", "before", "replaceWith"]);
function jsVarTaint(ctx, name) {
  if (ctx.env.has(name)) return ctx.env.get(name);
  if (isSensitiveName(name)) return SRC;
  return new Set();
}
function jsEval(ctx, n) {
  if (!n || typeof n.type !== "string") return new Set();
  switch (n.type) {
    case "Identifier":
      if (n.name === "console") return new Set();
      return jsVarTaint(ctx, n.name);
    case "Literal": return new Set();
    case "TemplateLiteral":
      return union(...n.expressions.map((e) => jsEval(ctx, e)));
    case "MemberExpression": {
      const prop = n.computed ? constStringJs(n.property) : n.property.name;
      if (n.object.name === "document" && prop === "cookie") return SRC;
      if (prop && isSensitiveName(prop)) return SRC;
      if (n.object.type === "Identifier" && prop) {
        const kt = ctx.keyEnv.get(n.object.name + "\0" + prop);
        if (kt) return kt;
      }
      return jsEval(ctx, n.object);
    }
    case "BinaryExpression": {
      const l = jsEval(ctx, n.left), r = jsEval(ctx, n.right);
      if (["==", "===", "!=", "!==", "<", ">", "<=", ">=", "instanceof", "in"].includes(n.operator))
        return new Set();
      return union(l, r);
    }
    case "LogicalExpression":
      return union(jsEval(ctx, n.left), jsEval(ctx, n.right));
    case "UnaryExpression": {
      const t = jsEval(ctx, n.argument);
      return n.operator === "!" || n.operator === "typeof" ? new Set() : t;
    }
    case "ConditionalExpression":
      jsEval(ctx, n.test);
      return union(jsEval(ctx, n.consequent), jsEval(ctx, n.alternate));
    case "AssignmentExpression": return jsAssign(ctx, n);
    case "ObjectExpression": {
      let t = new Set();
      for (const p of n.properties) {
        if (p.type === "SpreadElement") t = union(t, jsEval(ctx, p.argument));
        else t = union(t, jsEval(ctx, p.value));
      }
      moneyArrayCheck(ctx, n, "js");
      return t;
    }
    case "ArrayExpression":
      return union(...n.elements.filter(Boolean).map((e) => jsEval(ctx, e)));
    case "CallExpression": return jsCall(ctx, n);
    case "NewExpression":
      return union(...n.arguments.map((a) => jsEval(ctx, a)));
    case "ArrowFunctionExpression": case "FunctionExpression": {
      const key = "jsclosure:" + ctx.file + ":" + line(n) + ":" + n.loc.start.column;
      if (!functions.has(key))
        registerFunction(key, {
          params: n.params.map((p) => p.name),
          body: n.body.type === "BlockStatement" ? n.body
            : { type: "BlockStatement", body: [{ type: "ReturnStatement", argument: n.body, loc: n.loc }] },
          file: ctx.file, lang: "js", node: n,
        });
      ctx.lastClosure = key;
      return new Set();
    }
    case "AwaitExpression": case "YieldExpression":
      return jsEval(ctx, n.argument);
    case "SequenceExpression":
      return union(...n.expressions.map((e) => jsEval(ctx, e)));
    default: {
      let t = new Set();
      for (const v of Object.values(n)) {
        if (Array.isArray(v)) v.forEach((c) => { if (c?.type) t = union(t, jsEval(ctx, c)); });
        else if (v && typeof v === "object" && v.type) t = union(t, jsEval(ctx, v));
      }
      return t;
    }
  }
}
function jsAssign(ctx, n) {
  const right = jsEval(ctx, n.right);
  const cb = ctx.lastClosure; ctx.lastClosure = null;
  if (n.left.type === "Identifier") {
    ctx.env.set(n.left.name, n.operator === "=" ? right : union(jsVarTaint(ctx, n.left.name), right));
    if (n.right.type === "Identifier" && ctx.consoleAlias.has(n.right.name))
      ctx.consoleAlias.add(n.left.name);
    if (cb) ctx.cbEnv.set(n.left.name, cb);
    moneyAssignCheck(ctx, n.left.name, n.right, right);
  } else if (n.left.type === "MemberExpression") {
    const prop = n.left.computed ? constStringJs(n.left.property) : n.left.property.name;
    if (["innerHTML", "outerHTML", "textContent", "innerText"].includes(prop))
      sink(ctx, n, right, `DOM insertion via .${prop}`);
    if (n.left.object.type === "Identifier" && prop)
      ctx.keyEnv.set(n.left.object.name + "\0" + prop, right);
    jsEval(ctx, n.left.object);
  } else if (n.left.type === "ObjectPattern" || n.left.type === "ArrayPattern") {
    bindPattern(ctx, n.left, right);
  }
  return right;
}
function bindPattern(ctx, pattern, taint) {
  if (!pattern) return;
  if (pattern.type === "Identifier") ctx.env.set(pattern.name, taint);
  else if (pattern.type === "ObjectPattern")
    for (const p of pattern.properties) {
      const key = p.key?.name || p.key?.value;
      bindPattern(ctx, p.value, key && isSensitiveName(key) ? SRC : taint);
    }
  else if (pattern.type === "ArrayPattern")
    pattern.elements.forEach((e) => bindPattern(ctx, e, taint));
  else if (pattern.type === "RestElement") bindPattern(ctx, pattern.argument, taint);
  else if (pattern.type === "AssignmentPattern") bindPattern(ctx, pattern.left, taint);
}
function jsCall(ctx, n) {
  const callee = n.callee;
  const argTaints = n.arguments.map((a) => jsEval(ctx, a));
  if (callee.type === "MemberExpression") {
    const prop = callee.computed ? constStringJs(callee.property) : callee.property.name;
    const obj = callee.object;
    const isConsole = (obj.type === "Identifier" && ctx.consoleAlias.has(obj.name));
    if (isConsole) { // every console.* method, incl bracket form
      argTaints.forEach((t) => sink(ctx, n, t, `console.${prop || "?"}()`));
      return new Set();
    }
    if (prop && JS_DOM_SINKS.has(prop))
      argTaints.forEach((t) => sink(ctx, n, t, `DOM insertion via .${prop}()`));
    if (prop === "insertAdjacentHTML" || prop === "write" || prop === "writeln")
      argTaints.forEach((t) => sink(ctx, n, t, `DOM insertion via .${prop}()`));
    if (prop && ["log", "debug", "info", "warn", "error"].includes(prop) &&
        obj.type !== "Identifier") // logger object method, not a plain var
      argTaints.forEach((t) => sink(ctx, n, t, `logger .${prop}()`));
    if ((obj.name === "localStorage" || obj.name === "sessionStorage") &&
        prop === "getItem" && isSensitiveName(constStringJs(n.arguments[0])))
      return SRC;
    if (prop === "getItem" && isSensitiveName(constStringJs(n.arguments[0]))) return SRC;
    const via = prop ? callSummary(ctx, n, "jsmethod:" + prop, argTaints, `.${prop}()`) : null;
    if (via) return via;
    if (prop && isSensitiveName(prop)) return SRC;
    return union(jsEval(ctx, obj), ...argTaints);
  }
  if (callee.type === "Identifier") {
    if (ctx.consoleMethod.has(callee.name)) { // destructured const {log} = console
      argTaints.forEach((t) => sink(ctx, n, t, "console method (destructured alias)"));
      return new Set();
    }
    if (callee.name === "alert")
      argTaints.forEach((t) => sink(ctx, n, t, "alert()"));
    if (callee.name === "parseFloat" && ctx.reportHere &&
        (argTaints[0]?.has("src") || /cents/i.test(JSON.stringify(n.arguments[0]).slice(0, 200))))
      report(ctx.file, line(n), "float-money", "parseFloat on a money value; use integer cents");
    const key = ctx.cbEnv.get(callee.name) || "js:" + callee.name;
    const via = callSummary(ctx, n, key, argTaints, `${callee.name}()`);
    if (via) return via;
    if (isSensitiveName(callee.name)) return SRC;
    if (["Boolean", "isNaN", "isFinite"].includes(callee.name)) return new Set();
    return union(...argTaints);
  }
  jsEval(ctx, callee);
  return union(...argTaints);
}
function jsStmt(ctx, n) {
  if (!n || typeof n.type !== "string") return;
  switch (n.type) {
    case "Program": case "BlockStatement":
      n.body.forEach((s) => jsStmt(ctx, s)); return;
    case "ExpressionStatement": jsEval(ctx, n.expression); return;
    case "VariableDeclaration":
      for (const d of n.declarations) {
        const t = d.init ? jsEval(ctx, d.init) : new Set();
        const cb = ctx.lastClosure; ctx.lastClosure = null;
        if (d.id.type === "Identifier") {
          ctx.env.set(d.id.name, t);
          if (d.init?.type === "Identifier" && ctx.consoleAlias.has(d.init.name))
            ctx.consoleAlias.add(d.id.name);
          if (d.init?.type === "MemberExpression" &&
              d.init.object.type === "Identifier" && ctx.consoleAlias.has(d.init.object.name))
            ctx.consoleMethod.add(d.id.name); // const t = c.table
          if (cb) ctx.cbEnv.set(d.id.name, cb);
          if (d.init?.type === "ObjectExpression")
            for (const p of d.init.properties)
              if (p.type === "Property")
                ctx.keyEnv.set(d.id.name + "\0" + (p.key.name || p.key.value), jsEval(ctx, p.value));
          moneyAssignCheck(ctx, d.id.name, d.init, t);
        } else {
          if (d.init?.type === "Identifier" && ctx.consoleAlias.has(d.init.name) &&
              d.id.type === "ObjectPattern")
            for (const p of d.id.properties)
              if (p.value.type === "Identifier") ctx.consoleMethod.add(p.value.name);
          bindPattern(ctx, d.id, t);
        }
      }
      return;
    case "ReturnStatement":
      if (n.argument) for (const t of jsEval(ctx, n.argument)) ctx.returns.add(t);
      return;
    case "IfStatement":
      jsEval(ctx, n.test); jsStmt(ctx, n.consequent);
      if (n.alternate) jsStmt(ctx, n.alternate);
      return;
    case "FunctionDeclaration": case "ClassDeclaration": return; // via summaries
    case "ForStatement": case "ForOfStatement": case "ForInStatement": {
      const src = n.right ? jsEval(ctx, n.right) : new Set();
      if (n.left?.type === "VariableDeclaration")
        for (const d of n.left.declarations) bindPattern(ctx, d.id, src);
      if (n.init && n.init.type !== "VariableDeclaration") jsEval(ctx, n.init);
      if (n.test) jsEval(ctx, n.test);
      if (n.update) jsEval(ctx, n.update);
      jsStmt(ctx, n.body);
      return;
    }
    default:
      for (const v of Object.values(n)) {
        if (Array.isArray(v)) v.forEach((c) => { if (c?.type) jsStmt(ctx, c); });
        else if (v && typeof v === "object" && v.type) jsStmt(ctx, v);
      }
  }
}

// ---------- money rules ----------
function moneyAssignCheck(ctx, name, rhs, taint) {
  if (!ctx.reportHere || !rhs) return;
  // sell-below-buy, statically provable: price = cost * k, k < 1.
  if (/(sell|retail|price)/i.test(name) && taint.has("src")) {
    const lit = (x) => x?.kind === "number" ? x.value
      : x?.type === "Literal" && typeof x.value === "number" ? x.value : null;
    if ((rhs.kind === "bin" || rhs.type === "BinaryExpression") &&
        (rhs.type === "*" || rhs.operator === "*")) {
      const k = lit(rhs.left) ?? lit(rhs.right);
      if (k !== null && k < 1)
        report(ctx.file, line(rhs), "sell-below-buy",
          `${name} is supplier cost multiplied by ${k} (< 1)`);
    }
  }
  // float literal into a *_cents value.
  if (/cents/i.test(name)) {
    const v = rhs.kind === "number" ? rhs.value
      : rhs.type === "Literal" ? rhs.value : null;
    if (typeof v === "number" && !Number.isInteger(v))
      report(ctx.file, line(rhs), "float-money", `float literal assigned to ${name}; use integer cents`);
  }
}
function moneyArrayCheck(ctx, n, lang) {
  if (!ctx.reportHere) return;
  const entries = {};
  const items = lang === "php" ? (n.items || []).filter(Boolean) : (n.properties || []);
  for (const item of items) {
    const key = lang === "php"
      ? (item.key?.kind === "string" ? item.key.value : null)
      : (item.key?.name || item.key?.value);
    const val = lang === "php" ? item.value : item.value;
    const num = val?.kind === "number" ? val.value
      : val?.type === "Literal" && typeof val.value === "number" ? val.value : null;
    if (key && num !== null) entries[norm(key)] = num;
  }
  const cost = entries.suppliercost ?? entries.costprice ?? entries.wholesale;
  const sell = entries.retailprice ?? entries.sellprice ?? entries.price;
  if (cost !== undefined && sell !== undefined && sell < cost)
    report(ctx.file, line(n), "sell-below-buy",
      `literal sell price ${sell} is below literal supplier cost ${cost}`);
}
function moneyFunctionCheck(key, fn) {
  if (!inScope(fn.file)) return;
  const name = key.split(/[:]/).pop();
  if (!/(credit|debit|payout|refund)/i.test(name)) return;
  const text = JSON.stringify(fn.node).toLowerCase();
  // Only an executed balance write counts: in-memory aggregates and
  // SQL-string builders are judged at their executing call site.
  const touchesBalance = text.includes("balance") && text.includes("update") &&
    (text.includes("wpdb") || text.includes('"query"') || text.includes('"execute"'));
  if (touchesBalance && !text.includes("idempot"))
    report(fn.file, line(fn.node), "non-idempotent-money",
      `${name}() moves a balance with no idempotency key in the function`);
}

// ---------- summaries to fixpoint, then concrete top-level ----------
function analyseFunction(fn, summary) {
  const ctx = {
    file: fn.file, env: new Map(), keyEnv: new Map(), cbEnv: new Map(),
    consoleAlias: new Set(["console"]), consoleMethod: new Set(),
    guarded: false, summary, returns: new Set(),
    reportHere: inScope(fn.file), topLevel: false, lastClosure: null,
  };
  fn.params.forEach((p, i) => {
    if (p) ctx.env.set(p, isSensitiveName(p) ? SRC : new Set(["p" + i]));
  });
  if (fn.lang === "php") phpStmt(ctx, fn.body);
  else if (fn.body) jsStmt(ctx, fn.body);
  summary.returns = union(summary.returns, ctx.returns);
}
for (const [key, fn] of functions)
  summaries.set(key, { returns: new Set(), sinkParams: new Set(), sinkSource: false });
for (let pass = 0; pass < 4; pass++) {
  const before = JSON.stringify([...summaries.values()].map((s) =>
    [[...s.returns].sort(), [...s.sinkParams].sort(), s.sinkSource]));
  // Closures discovered during analysis join the index; give them summaries.
  for (const [key, fn] of functions)
    if (!summaries.has(key))
      summaries.set(key, { returns: new Set(), sinkParams: new Set(), sinkSource: false });
  for (const [key, fn] of functions) {
    if (!summaries.has(key))
      summaries.set(key, { returns: new Set(), sinkParams: new Set(), sinkSource: false });
    analyseFunction(fn, summaries.get(key));
  }
  const after = JSON.stringify([...summaries.values()].map((s) =>
    [[...s.returns].sort(), [...s.sinkParams].sort(), s.sinkSource]));
  if (before === after) break;
}
// Source-sink inside a function body is reported during summary
// analysis; dedupe identical findings from fixpoint passes below.
// Concrete top-level runs (PHP globals shared across files first).
for (const { file, lang, ast } of parsed) {
  const ctx = {
    file, env: new Map(), keyEnv: new Map(), cbEnv: new Map(),
    consoleAlias: new Set(["console"]), consoleMethod: new Set(),
    guarded: false, summary: null, returns: new Set(),
    reportHere: inScope(file), topLevel: lang === "php", lastClosure: null,
  };
  if (lang === "php") phpStmt(ctx, ast);
  else jsStmt(ctx, ast);
}
for (const [key, fn] of functions) moneyFunctionCheck(key, fn);

// Money-path changes need policy approval (review + security exact
// head), carried over from Story 140 intent; existing forbidden-path
// behaviour in sabotage_suite.py is untouched.
if (changed && !policyApproved)
  for (const f of changed)
    if (MONEY_PATH.test(f) && /\.(php|js|mjs|sql)$/.test(f))
      report(f, 1, "money-path-needs-policy",
        "money/supplier/schema path changed without policy-approved label");

const seen = new Set();
const unique = findings.filter((f) => {
  const k = `${f.file}:${f.line}:${f.rule}:${f.detail}`;
  return seen.has(k) ? false : (seen.add(k), true);
});
for (const f of unique.sort((a, b) => (a.file + a.line).localeCompare(b.file + b.line)))
  console.log(`${f.file}:${f.line} [${f.rule}] ${f.detail}`);
console.log(unique.length
  ? `parser-gate: FAIL (${unique.length} finding(s), ${parsed.length} files parsed)`
  : `parser-gate: PASS (${parsed.length} files parsed, no findings)`);
process.exit(unique.length ? 1 : 0);
