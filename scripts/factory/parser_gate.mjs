#!/usr/bin/env node
// Story 158 (issue 239, Story 140 replacement): parser/AST money and
// secrecy gate. Real parsers only: php-parser (BSD-3-Clause, pinned in
// package.json) for PHP and acorn (MIT, pinned) for JavaScript. No
// regex taint tracking: sources, propagation, aliases, callbacks and
// guard dominance are decided on the AST. A file that fails to parse
// fails the gate; unknown is never PASS. Findings are full-scan:
// --changed never suppresses a finding, it only adds money-path and
// unscanned-executable checks, so deleting a guard or a source in
// one file cannot hide a sink in another.
//
// Honest limits (see stories/STORY-158-parser-ast-gate.md): static
// analysis, not a secrecy proof. Sources are recognised by sensitive
// names and credential superglobals, so a value renamed to a neutral
// name before entering analysed code is invisible; eval,
// variable-variables, reflection, runtime-built call names and
// encoded payloads are blind spots for review/security/runtime.
//
// Usage: node scripts/factory/parser_gate.mjs [--policy-approved]
//          [--changed a.php,b.js | --changed-file list.z] [paths...]
// Paths default to the repository root (vendor/node_modules/.git
// excluded from scanning; a changed executable file there fails).
import { readFileSync, readdirSync, statSync, existsSync } from "node:fs";
import { join, extname } from "node:path";
import * as acorn from "acorn";
import PhpParser from "php-parser";

const args = process.argv.slice(2);
const policyApproved = args.includes("--policy-approved");
let changed = null;
let changedMalformed = null;
const roots = [];
for (let i = 0; i < args.length; i++) {
  if (args[i] === "--changed") {
    const v = args[++i];
    const parts = v ? v.split(",") : [];
    if (!parts.length || parts.some((x) => !x || x !== x.trim() ||
        x.includes('"') || x.includes("\n")))
      changedMalformed = "--changed empty, quoted or malformed entry";
    else changed = new Set(parts);
  } else if (args[i] === "--changed-file") {
    const f = args[++i];
    if (!f || !existsSync(f)) changedMalformed = "--changed-file missing";
    else {
      const parts = readFileSync(f, "utf8").split("\0").filter(Boolean);
      if (!parts.length || parts.some((x) =>
          x.startsWith('"') && x.endsWith('"') && x.length > 1))
        changedMalformed = "--changed-file empty or quoted entry";
      else changed = new Set(parts);
    }
  } else if (args[i] !== "--policy-approved") roots.push(args[i]);
}
if (!roots.length) roots.push(".");

const findings = [];
const report = (file, line, rule, detail) =>
  findings.push({ file, line: line || 1, rule, detail });
if (changedMalformed)
  report("(gate)", 1, "changed-malformed", changedMalformed + "; failing closed");

// ---------- sensitive source names (sources only, no exemptions) ----------
const SENSITIVE = [
  "suppliercost", "supplierprice", "costprice", "wholesale", "buyprice",
  "purchaseprice", "purchasecost", "unitcost", "vendorcost", "costcents",
  "providerprice", "apikey", "accesskey", "supplierkey", "providerkey", "vendorkey", "secret", "password", "passwd",
  "userpass", "accesstoken", "authtoken", "bearertoken", "refreshtoken",
  "privatekey", "activationcode", "activationsecret", "phpsessid",
  "wordpressloggedin", "sessionid", "credential", "csrftoken",
  "useremail", "customeremail", "customerphone", "billingaddress",
  "qrpayload", "matchingid", "iccid", "token", "lpa",
];
const norm = (s) =>
  String(s).replace(/([a-z0-9])([A-Z])/g, "$1_$2").toLowerCase().replace(/[^a-z0-9]/g, "");
const isSensitiveName = (s) => {
  if (!s) return false;
  const n = norm(s);
  return SENSITIVE.some((k) =>
    k === "lpa" ? n === "lpa" || n.endsWith("lpa")
    : k === "token" ? n === "token" || n.endsWith("token")
    : n.includes(k));
};
const MONEY_PATH =
  /(wallet|ledger|payout|refund|checkout|provision|supplier|schema|migration|payment|balance|billing|money|credit|debit|price|cost|margin|topup|top_up|funds)/i;
const ADMIN_CAPS = new Set([
  "manage_options", "install_plugins", "activate_plugins", "delete_plugins",
  "edit_users", "promote_users", "remove_users", "create_users",
  "delete_users", "update_core", "upgrade_network", "setup_network",
  "manage_network", "manage_sites",
]);
const SRC = new Set(["src"]);
const union = (...sets) => new Set(sets.flatMap((s) => [...(s || [])]));
const line = (node) => node?.loc?.start?.line || 1;

// ---------- collect + parse ----------
const PHP_EXT = [".php", ".inc", ".phtml"];
const JS_EXT = [".js", ".mjs", ".cjs", ".jsx"];
function collect(path, out) {
  let st;
  try { st = statSync(path); } catch { return; }
  if (st.isDirectory()) {
    for (const e of readdirSync(path).sort()) {
      if (["node_modules", "vendor", ".git"].includes(e)) continue;
      collect(join(path, e), out);
    }
  } else if ([...PHP_EXT, ...JS_EXT].includes(extname(path))) out.push(path);
}
const files = [];
for (const r of roots) collect(r, files);
const phpEngine = new PhpParser.Engine({
  parser: { php7: true, debug: false, extractDoc: false },
  ast: { withPositions: true },
});
const parsed = [];
for (const file of files) {
  const code = readFileSync(file, "utf8");
  try {
    if (PHP_EXT.includes(extname(file)))
      parsed.push({ file, lang: "php", ast: phpEngine.parseCode(code, file) });
    else
      parsed.push({ file, lang: "js", ast: acorn.parse(code,
        { ecmaVersion: "latest", sourceType: "module", locations: true }) });
  } catch (e) {
    report(file, e.lineNumber || e.loc?.line, "parse-failure",
      `file does not parse, gate fails closed: ${String(e.message).split("\n")[0]}`);
  }
}
// Changed executable files that were not scanned fail closed.
if (changed) {
  const scanned = new Set(files.map((f) => f.replace(/^\.\//, "")));
  for (const f of changed) {
    const ext = extname(f.replace(/["']+$/, ""));
    if ([...PHP_EXT, ...JS_EXT, ".html", ".htm"].includes(ext) &&
        existsSync(f) && !scanned.has(f.replace(/^\.\//, "")))
      report(f, 1, "unscanned-executable",
        "changed executable file was not scanned (vendor/node_modules/html or outside scan roots)");
  }
}

// ---------- function index: key -> [fn] (collisions union) ----------
const functions = new Map();
const summaries = new Map();
const calledKeys = new Set();
const restCallbackKeys = new Set();
function registerFunction(key, fn) {
  if (!functions.has(key)) functions.set(key, []);
  if (!functions.get(key).includes(fn)) functions.get(key).push(fn);
  if (!summaries.has(key))
    summaries.set(key, { returns: new Set(), sinkParams: new Set(),
      sinkSource: false, sinkAt: null, outParams: new Map() });
  return key;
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
    let ns = "";
    walkPhp(ast, (n) => {
      if (n.kind === "namespace" && n.name) ns = n.name.toLowerCase() + "\\";
      if (n.kind === "function" && n.name?.name) {
        const fn = { params: n.arguments.map((a) => a.name?.name),
          byref: n.arguments.map((a) => !!a.byref), body: n.body, file, lang, node: n };
        registerFunction("php:" + ns + n.name.name.toLowerCase(), fn);
        registerFunction("php:" + n.name.name.toLowerCase(), fn);
      }
      if (n.kind === "class" && n.name?.name)
        for (const m of n.body || [])
          if (m.kind === "method" && m.name?.name) {
            const fn = { params: m.arguments.map((a) => a.name?.name),
              byref: m.arguments.map((a) => !!a.byref), body: m.body, file, lang, node: m };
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

// ---------- shared state ----------
const globalEnv = new Map(), globalCb = new Map(), globalSuper = new Map();
const propEnv = new Map();   // property name -> taint (object mutation)
const staticEnv = new Map(); // Class::prop -> taint
const exportedEnv = new Map(); // JS exported name -> taint
const varClass = new Map(); // PHP $var -> class name from new
function sink(ctx, node, taint, what) {
  if (!taint.size || ctx.guarded) return;
  if (ctx.summary) {
    for (const t of taint) {
      if (t === "src") {
        ctx.summary.sinkSource = true;
        ctx.summary.sinkAt = ctx.summary.sinkAt ||
          { file: ctx.file, line: line(node), what };
      } else ctx.summary.sinkParams.add(Number(t.slice(1)));
    }
  } else if (taint.has("src")) {
    report(ctx.file, line(node), "secrecy-leak", `sensitive value reaches ${what}`);
  }
}
function callSummary(ctx, node, key, argTaints, what, argNodes) {
  const s = summaries.get(key);
  if (!s || !functions.has(key)) return null;
  calledKeys.add(key);
  for (const i of s.sinkParams)
    if (argTaints[i]?.size)
      sink(ctx, node, argTaints[i], `${what} (parameter ${i + 1} is sunk inside the callee)`);
  if (s.sinkSource && !ctx.guarded) {
    if (ctx.summary) {
      ctx.summary.sinkSource = true;
      ctx.summary.sinkAt = ctx.summary.sinkAt || s.sinkAt;
    } else {
      report(ctx.file, line(node), "secrecy-leak",
        `call to ${what} runs a sink of a sensitive value (${s.sinkAt?.file}:${s.sinkAt?.line} ${s.sinkAt?.what}) without a dominating admin capability guard`);
    }
  }
  // Out-parameters: callee assigns taint into a by-ref parameter.
  if (argNodes) for (const [i, t] of s.outParams) {
    const a = argNodes[i];
    const name = a?.kind === "variable" ? a.name : a?.type === "Identifier" ? a.name : null;
    if (name && typeof name === "string") {
      let mapped = new Set();
      for (const label of t)
        mapped = label === "src" ? union(mapped, SRC)
          : union(mapped, argTaints[Number(label.slice(1))] || []);
      ctx.env.set(name, union(ctx.env.get(name) || [], mapped));
      if (ctx.topLevel) globalEnv.set(name, ctx.env.get(name));
    }
  }
  let out = new Set();
  for (const t of s.returns)
    out = t === "src" ? union(out, SRC)
      : union(out, argTaints[Number(t.slice(1))] || []);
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
  if (n.type === "TemplateLiteral" && !n.expressions.length)
    return n.quasis[0].value.cooked;
  return null;
};
function snapshot(ctx) {
  return {
    env: new Map(ctx.env), keyEnv: new Map(ctx.keyEnv),
    cbEnv: new Map(ctx.cbEnv), superAlias: new Map(ctx.superAlias),
    consoleAlias: new Set(ctx.consoleAlias),
    consoleMethod: new Set(ctx.consoleMethod),
  };
}
function restore(ctx, snap) {
  for (const k of ["env", "keyEnv", "cbEnv", "superAlias"]) {
    ctx[k].clear();
    for (const [a, b] of snap[k]) ctx[k].set(a, b);
  }
  for (const k of ["consoleAlias", "consoleMethod"]) {
    ctx[k].clear();
    for (const a of snap[k]) ctx[k].add(a);
  }
}
function mergeInto(ctx, a, b) {
  const mergeMap = (x, y) => {
    const out = new Map(x);
    for (const [k, v] of y)
      out.set(k, v instanceof Set ? union(out.get(k) || [], v) : (out.get(k) ?? v));
    return out;
  };
  restore(ctx, { env: mergeMap(a.env, b.env),
    keyEnv: mergeMap(a.keyEnv, b.keyEnv), cbEnv: mergeMap(a.cbEnv, b.cbEnv),
    superAlias: mergeMap(a.superAlias, b.superAlias),
    consoleAlias: new Set([...a.consoleAlias, ...b.consoleAlias]),
    consoleMethod: new Set([...a.consoleMethod, ...b.consoleMethod]) });
}
function newCtx(file, lang) {
  return { file, lang, env: new Map(), keyEnv: new Map(), cbEnv: new Map(),
    superAlias: new Map(), consoleAlias: new Set(["console"]),
    consoleMethod: new Set(), guarded: false, summary: null,
    returns: new Set(), topLevel: false, lastClosure: null,
    globalVars: new Set(), extracted: null, paramNames: [] };
}

// ---------- PHP ----------
const SUPERGLOBALS = ["_COOKIE", "_SERVER", "_SESSION", "_ENV",
  "_GET", "_POST", "_REQUEST", "_FILES", "GLOBALS"];
const PHP_SINK_FUNCS = new Set([
  "printf", "vprintf", "error_log", "syslog", "wp_mail", "mail",
  "wp_send_json", "wp_send_json_success", "wp_send_json_error",
  "wp_die", "header", "trigger_error", "setcookie", "fwrite",
  "fprintf", "rest_ensure_response",
]);
const PHP_BOOL_FUNCS = new Set([
  "isset", "empty", "is_array", "is_string", "is_int", "is_numeric",
  "is_bool", "is_null", "is_object", "in_array", "array_key_exists",
  "strlen", "count", "current_user_can", "hash", "hash_hmac", "md5",
  "sha1", "password_hash", "password_verify", "hash_equals", "wp_salt",
]);
const PSR3 = ["emergency", "alert", "critical", "error", "warning",
  "notice", "info", "debug", "log"];
function superOffsetTaint(superName, key) {
  if (superName === "_COOKIE" || superName === "_SESSION") return SRC;
  if (!key) return SRC; // dynamic key into a credential superglobal
  if (superName === "_SERVER")
    return /^(php_auth|http_cookie|http_authorization|authorization)/i.test(key) ||
      isSensitiveName(key) ? SRC : new Set();
  return isSensitiveName(key) ? SRC : new Set();
}
function phpVarTaint(ctx, name) {
  if (ctx.env.has(name)) return ctx.env.get(name);
  if (globalEnv.has(name)) return globalEnv.get(name);
  if (isSensitiveName(name)) return SRC;
  if (ctx.env.has("\0extracted")) return ctx.env.get("\0extracted");
  return new Set();
}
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
    if (PHP_SINK_FUNCS.has(s.toLowerCase())) return "sink:" + s.toLowerCase();
    return "php:" + s.toLowerCase();
  }
  return null;
}
function invokePhpCallback(ctx, node, key, argTaints, argNodes) {
  if (!key) return null;
  if (key.startsWith("sink:")) {
    argTaints.forEach((t) => sink(ctx, node, t, `${key.slice(5)}() via callback`));
    return new Set();
  }
  return callSummary(ctx, node, key, argTaints, "callback", argNodes);
}
function phpEval(ctx, n) {
  if (!n || typeof n !== "object") return new Set();
  switch (n.kind) {
    case "variable": {
      if (typeof n.name !== "string") return phpEval(ctx, n.name);
      if (SUPERGLOBALS.includes(n.name)) return SRC; // whole superglobal
      return phpVarTaint(ctx, n.name);
    }
    case "offsetlookup": {
      const what = n.what;
      const key = n.offset?.kind === "string" ? n.offset.value
        : n.offset?.kind === "identifier" ? n.offset.name : null;
      if (what.kind === "variable" && SUPERGLOBALS.includes(what.name)) {
        if (what.name === "GLOBALS" && key) return phpVarTaint(ctx, key);
        return superOffsetTaint(what.name, key);
      }
      if (what.kind === "variable" && typeof what.name === "string") {
        const sup = ctx.superAlias.get(what.name) || globalSuper.get(what.name);
        if (sup) return superOffsetTaint(sup, key);
        if (key) {
          const kt = ctx.keyEnv.get(what.name + "\0" + key);
          if (kt) return kt;
        }
      }
      if (key && isSensitiveName(key)) return SRC;
      return union(phpEval(ctx, what), n.offset ? phpEval(ctx, n.offset) : []);
    }
    case "propertylookup": case "nullsafepropertylookup": {
      const name = n.offset?.name || constStringPhp(n.offset);
      if (name && isSensitiveName(name)) return SRC;
      if (name && propEnv.has(name)) return union(propEnv.get(name), phpEval(ctx, n.what));
      return phpEval(ctx, n.what);
    }
    case "staticlookup": {
      const name = n.offset?.name;
      const cls = n.what?.name?.toLowerCase();
      if (name && isSensitiveName(name)) return SRC;
      if (cls && name && staticEnv.has(cls + "::" + name))
        return staticEnv.get(cls + "::" + name);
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
        return new Set();
      return union(l, r);
    }
    case "unary": {
      const t = phpEval(ctx, n.what);
      return n.type === "!" ? new Set() : t;
    }
    case "cast": {
      const t = phpEval(ctx, n.expr);
      if ((n.type === "float" || n.type === "double") && t.has("src"))
        report(ctx.file, line(n), "float-money",
          "float cast on a sensitive money value; use integer cents");
      return n.type === "bool" || n.type === "boolean" ? new Set() : t;
    }
    case "retif": { // ternary, capability-guarded branch declassifies
      phpEval(ctx, n.test);
      const pol = capPolarity(n.test);
      const trueT = n.trueExpr
        ? (pol === "pos" ? (phpEval({ ...ctx, guarded: true }, n.trueExpr), new Set())
                         : phpEval(ctx, n.trueExpr))
        : phpEval(ctx, n.test);
      const falseT = pol === "neg"
        ? (phpEval({ ...ctx, guarded: true }, n.falseExpr), new Set())
        : phpEval(ctx, n.falseExpr);
      return union(trueT, falseT);
    }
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
      const key = "closure:" + ctx.file + ":" + line(n) + ":" +
        (n.loc?.start?.column || 0);
      const captures = new Map();
      for (const u of n.uses || []) {
        const nm = u.name?.name || u.name;
        if (nm) captures.set(nm, phpVarTaint(ctx, nm));
      }
      for (const [k, v] of ctx.env) if (!captures.has(k)) captures.set(k, v);
      const isNewPhpClosure = !functions.has(key);
      registerFunction(key, {
        params: n.arguments.map((a) => a.name?.name),
        byref: n.arguments.map((a) => !!a.byref),
        body: n.kind === "arrowfunc" ? [{ kind: "return", expr: n.body, loc: n.loc }] : n.body,
        file: ctx.file, lang: "php", node: n, captures,
      });
      if (isNewPhpClosure)
        for (const fn of functions.get(key)) analyseFunction(fn, summaries.get(key));
      ctx.lastClosure = key;
      return new Set();
    }
    case "print":
      sink(ctx, n, phpEval(ctx, n.expression), "print output");
      return new Set();
    case "exit": case "die":
      if (n.expression) sink(ctx, n, phpEval(ctx, n.expression), "exit/die output");
      return new Set();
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
  const setVar = (name, t) => {
    ctx.env.set(name, t);
    if (ctx.topLevel || ctx.globalVars.has(name)) globalEnv.set(name, t);
    const pi = ctx.paramNames.indexOf(name);
    if (ctx.summary && pi >= 0) {
      const prev = ctx.summary.outParams.get(pi) || new Set();
      ctx.summary.outParams.set(pi, union(prev, t));
    }
  };
  if (left.kind === "variable" && typeof left.name === "string") {
    let t = n.operator === "=" ? right : union(phpVarTaint(ctx, left.name), right);
    if (/(sell|retail|price)/i.test(left.name) && isProvableMarkup(n.right))
      t = new Set();
    setVar(left.name, t);
    if (n.right.kind === "variable" && SUPERGLOBALS.includes(n.right.name)) {
      ctx.superAlias.set(left.name, n.right.name);
      if (ctx.topLevel) globalSuper.set(left.name, n.right.name);
    } else if (n.operator === "=") ctx.superAlias.delete(left.name);
    if (cb) { ctx.cbEnv.set(left.name, cb); if (ctx.topLevel) globalCb.set(left.name, cb); }
    if (n.right.kind === "new" && n.right.what?.name)
      varClass.set(left.name, n.right.what.name.toLowerCase());
    if (n.right.kind === "array")
      for (const item of n.right.items.filter(Boolean)) {
        const k = item.key?.kind === "string" ? item.key.value : null;
        if (k) ctx.keyEnv.set(left.name + "\0" + k, phpEval(ctx, item.value));
      }
    moneyAssignCheck(ctx, left.name, n.right, right);
  } else if (left.kind === "offsetlookup" || left.kind === "propertylookup" ||
             left.kind === "staticlookup") {
    const name = left.offset?.name || constStringPhp(left.offset);
    if (left.kind === "staticlookup" && left.what?.name && name)
      staticEnv.set(left.what.name.toLowerCase() + "::" + name,
        n.operator === "=" ? right : union(staticEnv.get(left.what.name.toLowerCase() + "::" + name) || [], right));
    if (name) propEnv.set(name, n.operator === "=" ? right
      : union(propEnv.get(name) || [], right));
    if (left.what?.kind === "variable" && left.what.name === "GLOBALS" && name)
      globalEnv.set(name, right);
    if (left.what?.kind === "variable" && typeof left.what.name === "string" && name)
      ctx.keyEnv.set(left.what.name + "\0" + name, right);
    if (left.what?.kind === "variable" && typeof left.what.name === "string" &&
        !SUPERGLOBALS.includes(left.what.name))
      setVar(left.what.name, union(phpVarTaint(ctx, left.what.name), right));
    if (["Body", "AltBody"].includes(name))
      sink(ctx, n, right, `mail body property ->${name}`);
    phpEval(ctx, left.what);
  } else if (left.kind === "list" || left.kind === "array") {
    // Destructuring: ['supplier_cost' => $x] = $plan; list($a) = ...
    for (const item of (left.items || []).filter(Boolean)) {
      const v = item.value || item;
      const k = item.key?.kind === "string" ? item.key.value : null;
      let t = right;
      if (k && isSensitiveName(k)) t = SRC;
      else if (k && n.right.kind === "variable" && typeof n.right.name === "string")
        t = ctx.keyEnv.get(n.right.name + "\0" + k) || right;
      if (v.kind === "variable" && typeof v.name === "string") setVar(v.name, t);
      else if (v.kind === "array" || v.kind === "list")
        phpAssign(ctx, { kind: "assign", left: v, right: n.right, operator: "=", loc: n.loc });
    }
  }
  return right;
}
function phpCall(ctx, n) {
  const what = n.what;
  const args = n.arguments || [];
  if (what.kind === "closure" || what.kind === "arrowfunc") { // IIFE
    phpEval(ctx, what);
    const key = ctx.lastClosure; ctx.lastClosure = null;
    const argTaints = args.map((a) => phpEval(ctx, a));
    return invokePhpCallback(ctx, n, key, argTaints, args) ?? union(...argTaints);
  }
  if (what.kind === "propertylookup" || what.kind === "nullsafepropertylookup" ||
      what.kind === "staticlookup") {
    const method = (what.offset?.name || constStringPhp(what.offset) || "").toLowerCase();
    const objTaint = what.kind === "staticlookup" ? new Set() : phpEval(ctx, what.what);
    const argTaints = args.map((a) => phpEval(ctx, a));
    if (PSR3.includes(method) || ["send_json", "json", "send"].includes(method))
      argTaints.forEach((t) => sink(ctx, n, t, `->${method}() output/log/response`));
    if (/(tool_output|tool_result|llm_output)/.test(method))
      argTaints.forEach((t) => sink(ctx, n, t, `->${method}() language-model tool output`));
    const cls = what.kind === "staticlookup"
      ? what.what?.name?.toLowerCase()
      : (what.what?.kind === "variable" ? varClass.get(what.what.name) : null);
    const key = cls && functions.has(`php:${cls}::${method}`)
      ? `php:${cls}::${method}` : "phpmethod:" + method;
    const via = callSummary(ctx, n, key, argTaints, `${method}()`, args);
    if (via) return via;
    if (isSensitiveName(method)) return SRC;
    return union(objTaint, ...argTaints);
  }
  if (what.kind === "variable" && typeof what.name === "string") {
    const argTaints = args.map((a) => phpEval(ctx, a));
    const key = resolvePhpCallback(ctx, what);
    if (key) {
      const via = invokePhpCallback(ctx, n, key, argTaints, args);
      if (via) return via;
    }
    return union(phpVarTaint(ctx, what.name), ...argTaints);
  }
  const name = (what.name || "").toLowerCase().replace(/^\\/, "");
  const short = name.split("\\").pop();
  const argTaints = args.map((a) => phpEval(ctx, a));
  if (short === "call_user_func" || short === "call_user_func_array") {
    const key = resolvePhpCallback(ctx, args[0]) ||
      (args[0]?.kind === "closure" || args[0]?.kind === "arrowfunc"
        ? (phpEval(ctx, args[0]), ctx.lastClosure) : null);
    ctx.lastClosure = null;
    const rest = short === "call_user_func_array" && args[1]?.kind === "array"
      ? args[1].items.filter(Boolean).map((i) => phpEval(ctx, i.value))
      : argTaints.slice(1);
    const restNodes = short === "call_user_func_array" ? [] : args.slice(1);
    if (key) {
      const via = invokePhpCallback(ctx, n, key, rest, restNodes);
      if (via) return via;
    }
    return union(...rest);
  }
  if (["array_map", "array_filter", "usort", "uasort", "uksort",
       "array_walk", "array_reduce"].includes(short)) {
    phpEval(ctx, args[0]);
    const key = resolvePhpCallback(ctx, args[0]) || ctx.lastClosure;
    ctx.lastClosure = null;
    const elem = argTaints[1] || new Set();
    if (key) {
      const via = invokePhpCallback(ctx, n, key, [elem, elem], []);
      if (via) return via;
    }
    return union(...argTaints);
  }
  if (["add_action", "add_filter"].includes(short)) {
    const key = resolvePhpCallback(ctx, args[1]) ||
      (args[1] ? (phpEval(ctx, args[1]), ctx.lastClosure) : null);
    ctx.lastClosure = null;
    if (key) invokePhpCallback(ctx, n, key, [new Set(), new Set()], []);
    return new Set();
  }
  if (short === "register_rest_route") {
    walkPhp(args[2] || {}, (x) => {
      if (x.kind === "entry" || (x.key && x.value)) {
        const k = x.key?.kind === "string" ? x.key.value : null;
        if (k === "callback") {
          const key = resolvePhpCallback(ctx, x.value);
          if (key) { restCallbackKeys.add(key); calledKeys.add(key); }
        }
      }
    });
    return new Set();
  }
  if (short === "extract") {
    if (args[0]?.kind === "array")
      for (const item of args[0].items.filter(Boolean)) {
        const k = item.key?.kind === "string" ? item.key.value : null;
        if (k) ctx.env.set(k, phpEval(ctx, item.value));
      }
    else {
      if (args[0]?.kind === "variable" && typeof args[0].name === "string")
        for (const [k, v] of ctx.keyEnv)
          if (k.startsWith(args[0].name + "\0"))
            ctx.env.set(k.slice(args[0].name.length + 1), v);
      ctx.env.set("\0extracted",
        union(ctx.env.get("\0extracted"), argTaints[0] || []));
    }
    return new Set();
  }
  if (PHP_SINK_FUNCS.has(short) || /(^|_)(log|debug|trace)(_|$)/.test(short) ||
      /(tool_output|tool_result|llm_output)/.test(short))
    argTaints.forEach((t) => sink(ctx, n, t, `${short}() output/log/email/response`));
  if (short === "print_r" || short === "var_dump" || short === "var_export") {
    const returnsString = args[1]?.kind === "boolean" && args[1].value === true;
    if (!returnsString) argTaints.forEach((t) => sink(ctx, n, t, `${short}() output`));
    return union(...argTaints);
  }
  if (short === "session_id" || short === "wp_get_session_token" ||
      short === "wp_create_nonce") return SRC;
  if ((short === "get_option" || short === "getenv" || short === "constant") &&
      isSensitiveName(constStringPhp(args[0]))) return SRC;
  if (short === "floatval" || short === "doubleval") {
    if (argTaints[0]?.has("src"))
      report(ctx.file, line(n), "float-money", `${short}() on a sensitive money value`);
    return argTaints[0] || new Set();
  }
  const via = callSummary(ctx, n, "php:" + name, argTaints, `${short}()`, args) ??
    (name !== short ? callSummary(ctx, n, "php:" + short, argTaints, `${short}()`, args) : null);
  if (via) return via;
  if (PHP_BOOL_FUNCS.has(short)) return new Set();
  if (/^wp_remote_(get|post|request|retrieve_)/.test(short) ||
      short === "curl_exec") return new Set(); // HTTP response: fresh data
  if (isSensitiveName(short)) return SRC;
  return union(...argTaints);
}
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
  if (n.kind === "call" && (n.what.name || "").toLowerCase().endsWith("current_user_can")) {
    const cap = constStringPhp(n.arguments?.[0]);
    return cap && ADMIN_CAPS.has(cap) ? "pos" : null; // 'read' never excuses
  }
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
    if (s.kind === "if" && capPolarity(s.test) === "neg" &&
        isExitStmt(s.body) && !s.alternate)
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
      const pol = capPolarity(n.test);
      const pre = snapshot(ctx);
      phpStmt({ ...ctx, guarded: ctx.guarded || pol === "pos" }, n.body);
      const thenSnap = snapshot(ctx);
      restore(ctx, snapshot({ ...ctx, ...pre }));
      if (n.alternate)
        phpStmt({ ...ctx, guarded: ctx.guarded || pol === "neg" }, n.alternate);
      const elseSnap = snapshot(ctx);
      mergeInto(ctx, thenSnap, elseSnap); // branch join: union, never erase
      return;
    }
    case "return":
      if (n.expr) for (const t of phpEval(ctx, n.expr)) ctx.returns.add(t);
      return;
    case "throw":
      sink(ctx, n, phpEval(ctx, n.what || n.expr), "thrown exception message");
      return;
    case "foreach": {
      const t = phpEval(ctx, n.source);
      const pre = snapshot(ctx);
      if (n.value?.kind === "variable") ctx.env.set(n.value.name, t);
      if (n.key?.kind === "variable") ctx.env.set(n.key.name, t);
      phpStmt(ctx, n.body);
      mergeInto(ctx, pre, snapshot(ctx));
      return;
    }
    case "while": case "do": case "for": case "switch": case "try": {
      const pre = snapshot(ctx);
      for (const v of Object.values(n)) {
        if (Array.isArray(v)) v.forEach((c) => { if (c?.kind) phpStmt(ctx, c); });
        else if (v && typeof v === "object" && v.kind && v.kind !== "variable") phpStmt(ctx, v);
      }
      mergeInto(ctx, pre, snapshot(ctx));
      return;
    }
    case "function": case "class": case "method": case "interface":
    case "trait": case "enum": case "declare":
      return;
    case "namespace":
      if (n.children) phpBlock(ctx, n.children);
      return;
    case "global":
      (n.items || []).forEach((i) => {
        if (i.name) { ctx.globalVars.add(i.name); ctx.env.set(i.name, phpVarTaint(ctx, i.name)); }
      });
      return;
    default:
      for (const v of Object.values(n)) {
        if (Array.isArray(v)) v.forEach((c) => { if (c?.kind) phpStmt(ctx, c); });
        else if (v && typeof v === "object" && v.kind) phpStmt(ctx, v);
      }
  }
}

// ---------- JS ----------
const JS_DOM_SINKS = new Set(["html", "append", "prepend", "text", "after",
  "before", "replaceWith", "appendChild", "replaceChildren",
  "insertAdjacentText", "insertAdjacentHTML"]);
function jsVarTaint(ctx, name) {
  if (ctx.env.has(name)) return ctx.env.get(name);
  if (exportedEnv.has(name)) return exportedEnv.get(name);
  if (isSensitiveName(name)) return SRC;
  return new Set();
}
function isConsoleMember(ctx, n) {
  return n?.type === "MemberExpression" && n.object.type === "Identifier" &&
    ctx.consoleAlias.has(n.object.name);
}
function jsEval(ctx, n) {
  if (!n || typeof n.type !== "string") return new Set();
  switch (n.type) {
    case "Identifier":
      return n.name === "console" ? new Set() : jsVarTaint(ctx, n.name);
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
      if (prop && propEnv.has(prop))
        return union(propEnv.get(prop), jsEval(ctx, n.object));
      return jsEval(ctx, n.object);
    }
    case "BinaryExpression": {
      const l = jsEval(ctx, n.left), r = jsEval(ctx, n.right);
      if (["==", "===", "!=", "!==", "<", ">", "<=", ">=", "instanceof", "in"]
          .includes(n.operator)) return new Set();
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
    case "NewExpression": {
      const argTaints = n.arguments.map((a) => jsEval(ctx, a));
      if (n.callee.name === "Error" || /Error$/.test(n.callee.name || ""))
        argTaints.forEach((t) => sink(ctx, n, t, "thrown error message"));
      return union(...argTaints);
    }
    case "ArrowFunctionExpression": case "FunctionExpression": {
      const key = "jsclosure:" + ctx.file + ":" + line(n) + ":" + n.loc.start.column;
      const isNewJsClosure = !functions.has(key);
      registerFunction(key, {
        params: n.params.map((p) => p.name),
        body: n.body.type === "BlockStatement" ? n.body
          : { type: "BlockStatement", loc: n.loc,
              body: [{ type: "ReturnStatement", argument: n.body, loc: n.loc }] },
        file: ctx.file, lang: "js", node: n, captures: new Map(ctx.env),
      });
      if (isNewJsClosure)
        for (const fn of functions.get(key)) analyseFunction(fn, summaries.get(key));
      ctx.lastClosure = key;
      return new Set();
    }
    case "AwaitExpression": case "YieldExpression":
      return jsEval(ctx, n.argument);
    case "SequenceExpression":
      return union(...n.expressions.map((e) => jsEval(ctx, e)));
    case "ImportExpression": return new Set();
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
function noteConsoleBinding(ctx, name, rhs) {
  if (!rhs) return;
  if (rhs.type === "Identifier" && ctx.consoleAlias.has(rhs.name))
    ctx.consoleAlias.add(name);
  if (isConsoleMember(ctx, rhs)) ctx.consoleMethod.add(name);
  if (rhs.type === "CallExpression" && rhs.callee.type === "MemberExpression" &&
      (rhs.callee.computed ? constStringJs(rhs.callee.property)
                           : rhs.callee.property.name) === "bind" &&
      isConsoleMember(ctx, rhs.callee.object))
    ctx.consoleMethod.add(name); // console.log.bind(console)
}
function jsAssign(ctx, n) {
  const right = jsEval(ctx, n.right);
  const cb = ctx.lastClosure; ctx.lastClosure = null;
  if (n.left.type === "Identifier") {
    ctx.env.set(n.left.name, n.operator === "=" &&
      /(sell|retail|price)/i.test(n.left.name) && isProvableMarkup(n.right)
      ? new Set()
      : n.operator === "=" ? right : union(jsVarTaint(ctx, n.left.name), right));
    noteConsoleBinding(ctx, n.left.name, n.right);
    if (cb) ctx.cbEnv.set(n.left.name, cb);
    moneyAssignCheck(ctx, n.left.name, n.right, right);
  } else if (n.left.type === "MemberExpression") {
    const prop = n.left.computed ? constStringJs(n.left.property)
      : n.left.property.name;
    const objProp = n.left.object.type === "MemberExpression"
      ? (n.left.object.computed ? constStringJs(n.left.object.property)
                                : n.left.object.property.name) : null;
    if (["innerHTML", "outerHTML", "textContent", "innerText"].includes(prop))
      sink(ctx, n, right, `DOM insertion via .${prop}`);
    if (objProp === "dataset") sink(ctx, n, right, "DOM insertion via dataset");
    if (prop === "href" && (n.left.object.name === "location" || objProp === "location"))
      sink(ctx, n, right, "navigation via location.href");
    if (prop) propEnv.set(prop, n.operator === "=" ? right
      : union(propEnv.get(prop) || [], right));
    if (n.left.object.type === "Identifier" && prop)
      ctx.keyEnv.set(n.left.object.name + "\0" + prop, right);
    jsEval(ctx, n.left.object);
  } else if (n.left.type === "ObjectPattern" || n.left.type === "ArrayPattern") {
    bindPattern(ctx, n.left, right);
  }
  return right;
}
function bindPattern(ctx, pattern, taint, srcNode) {
  if (!pattern) return;
  if (pattern.type === "Identifier") ctx.env.set(pattern.name, taint);
  else if (pattern.type === "ObjectPattern")
    for (const p of pattern.properties) {
      const key = p.key?.name || p.key?.value;
      let t = key && isSensitiveName(key) ? SRC : taint;
      if (srcNode?.type === "Identifier" && key && !isSensitiveName(key)) {
        const kt = ctx.keyEnv.get(srcNode.name + "\0" + key);
        if (kt) t = kt;
        else if (!taint.has("src")) t = taint;
      }
      bindPattern(ctx, p.value, t);
    }
  else if (pattern.type === "ArrayPattern")
    pattern.elements.forEach((e) => bindPattern(ctx, e, taint));
  else if (pattern.type === "RestElement") bindPattern(ctx, pattern.argument, taint);
  else if (pattern.type === "AssignmentPattern") bindPattern(ctx, pattern.left, taint);
}
function jsCallbackKey(ctx, n) {
  if (!n) return null;
  if (n.type === "Identifier")
    return ctx.cbEnv.get(n.name) || (functions.has("js:" + n.name) ? "js:" + n.name : null);
  if (n.type === "ArrowFunctionExpression" || n.type === "FunctionExpression") {
    jsEval(ctx, n);
    const k = ctx.lastClosure; ctx.lastClosure = null;
    return k;
  }
  if (n.type === "MemberExpression") {
    const prop = n.computed ? constStringJs(n.property) : n.property.name;
    if (prop && functions.has("jsmethod:" + prop)) return "jsmethod:" + prop;
  }
  return null;
}
function jsCall(ctx, n) {
  const callee = n.callee;
  if (callee.type === "ArrowFunctionExpression" ||
      callee.type === "FunctionExpression") { // IIFE
    const key = jsCallbackKey(ctx, callee);
    const argTaints = n.arguments.map((a) => jsEval(ctx, a));
    if (key) {
      const via = callSummary(ctx, n, key, argTaints, "IIFE callback", n.arguments);
      if (via) return via;
    }
    return union(...argTaints);
  }
  const argTaints = n.arguments.map((a) => jsEval(ctx, a));
  if (callee.type === "MemberExpression") {
    const prop = callee.computed ? constStringJs(callee.property)
      : callee.property.name;
    const obj = callee.object;
    if (obj.type === "Identifier" && ctx.consoleAlias.has(obj.name)) {
      argTaints.forEach((t) => sink(ctx, n, t, `console.${prop || "?"}()`));
      return new Set();
    }
    if (prop && JS_DOM_SINKS.has(prop))
      argTaints.forEach((t) => sink(ctx, n, t, `DOM insertion via .${prop}()`));
    if (prop === "write" || prop === "writeln")
      argTaints.forEach((t) => sink(ctx, n, t, `DOM insertion via .${prop}()`));
    if (prop === "setAttribute" && argTaints[1])
      sink(ctx, n, argTaints[1], "DOM insertion via setAttribute");
    if (prop === "assign" && obj.name === "location")
      argTaints.forEach((t) => sink(ctx, n, t, "navigation via location.assign"));
    if (prop === "alert" && obj.name === "window")
      argTaints.forEach((t) => sink(ctx, n, t, "window.alert()"));
    if (prop && PSR3.includes(prop) &&
        (obj.type !== "Identifier" || ["logger", "winston", "log"].includes(obj.name)))
      argTaints.forEach((t) => sink(ctx, n, t, `logger .${prop}()`));
    if (prop && ["json", "send", "end"].includes(prop) &&
        obj.type === "Identifier" && ["res", "response", "resp"].includes(obj.name))
      argTaints.forEach((t) => sink(ctx, n, t, `HTTP response via ${obj.name}.${prop}()`));
    if (prop && /(tool_output|tool_result|llm_output)/.test(prop))
      argTaints.forEach((t) => sink(ctx, n, t, `.${prop}() language-model tool output`));
    if (["forEach", "map", "filter", "then", "catch", "finally"].includes(prop)) {
      const key = jsCallbackKey(ctx, n.arguments[0]);
      const elem = jsEval(ctx, obj);
      if (key) {
        const via = callSummary(ctx, n, key, [elem], `.${prop}() callback`, []);
        if (via) return via;
      }
      return union(elem, ...argTaints);
    }
    if (["test", "includes", "indexOf", "search"].includes(prop))
      return new Set(); // boolean/number result
    if (prop === "match") {
      // A literal regex whose captures are literal alternations
      // constrains the result (e.g. consent choice); wildcard
      // captures keep taint.
      const pat = n.arguments[0]?.regex?.pattern || "";
      if (pat && !/\(\?![^)]*[.[]/.test(pat.replace(/\(\?[:=!]/g, "(")))
        return new Set();
      return jsEval(ctx, obj);
    }
    if ((obj.name === "localStorage" || obj.name === "sessionStorage" ||
         prop === "getItem") && prop === "getItem" &&
        isSensitiveName(constStringJs(n.arguments[0]))) return SRC;
    const via = prop ? callSummary(ctx, n, "jsmethod:" + prop, argTaints,
      `.${prop}()`, n.arguments) : null;
    if (via) return via;
    if (prop && isSensitiveName(prop)) return SRC;
    return union(jsEval(ctx, obj), ...argTaints);
  }
  if (callee.type === "Identifier") {
    if (ctx.consoleMethod.has(callee.name)) {
      argTaints.forEach((t) => sink(ctx, n, t, "console method (alias)"));
      return new Set();
    }
    if (callee.name === "alert")
      argTaints.forEach((t) => sink(ctx, n, t, "alert()"));
    if (["setTimeout", "setInterval", "requestAnimationFrame"].includes(callee.name)) {
      const key = jsCallbackKey(ctx, n.arguments[0]);
      if (key) callSummary(ctx, n, key, [new Set()], `${callee.name} callback`, []);
      return new Set();
    }
    if (["parseFloat", "Number"].includes(callee.name) && argTaints[0]?.has("src"))
      report(ctx.file, line(n), "float-money",
        `${callee.name} on a sensitive money value; use integer cents`);
    const key = ctx.cbEnv.get(callee.name) || "js:" + callee.name;
    const via = callSummary(ctx, n, key, argTaints, `${callee.name}()`, n.arguments);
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
          noteConsoleBinding(ctx, d.id.name, d.init);
          if (cb) ctx.cbEnv.set(d.id.name, cb);
          if (d.init?.type === "ObjectExpression")
            for (const p of d.init.properties)
              if (p.type === "Property")
                ctx.keyEnv.set(d.id.name + "\0" + (p.key.name || p.key.value),
                  jsEval(ctx, p.value));
          moneyAssignCheck(ctx, d.id.name, d.init, t);
        } else {
          if (d.init?.type === "Identifier" && ctx.consoleAlias.has(d.init.name) &&
              d.id.type === "ObjectPattern")
            for (const p of d.id.properties)
              if (p.value.type === "Identifier") ctx.consoleMethod.add(p.value.name);
          bindPattern(ctx, d.id, t, d.init);
        }
      }
      return;
    case "ReturnStatement":
      if (n.argument) for (const t of jsEval(ctx, n.argument)) ctx.returns.add(t);
      return;
    case "ThrowStatement":
      sink(ctx, n, jsEval(ctx, n.argument), "thrown error");
      return;
    case "IfStatement": {
      jsEval(ctx, n.test);
      const pre = snapshot(ctx);
      jsStmt(ctx, n.consequent);
      const thenSnap = snapshot(ctx);
      restore(ctx, snapshot({ ...ctx, ...pre }));
      if (n.alternate) jsStmt(ctx, n.alternate);
      mergeInto(ctx, thenSnap, snapshot(ctx));
      return;
    }
    case "FunctionDeclaration": case "ClassDeclaration": return;
    case "ImportDeclaration":
      for (const s of n.specifiers) {
        const imported = s.imported?.name || s.local.name;
        if (exportedEnv.has(imported)) ctx.env.set(s.local.name, exportedEnv.get(imported));
        if (functions.has("js:" + imported)) ctx.cbEnv.set(s.local.name, "js:" + imported);
      }
      return;
    case "ExportNamedDeclaration": case "ExportDefaultDeclaration": {
      if (n.declaration) {
        jsStmt(ctx, n.declaration);
        if (n.declaration.type === "VariableDeclaration")
          for (const d of n.declaration.declarations)
            if (d.id.type === "Identifier")
              exportedEnv.set(d.id.name, ctx.env.get(d.id.name) || new Set());
        if (n.declaration.id) exportedEnv.set(n.declaration.id.name, new Set());
      }
      for (const s of n.specifiers || [])
        exportedEnv.set(s.exported.name, jsVarTaint(ctx, s.local.name));
      return;
    }
    case "ForStatement": case "ForOfStatement": case "ForInStatement":
    case "WhileStatement": case "DoWhileStatement": case "TryStatement": {
      const pre = snapshot(ctx);
      const src = n.right ? jsEval(ctx, n.right) : new Set();
      if (n.left?.type === "VariableDeclaration")
        for (const d of n.left.declarations) bindPattern(ctx, d.id, src);
      if (n.init && n.init.type !== "VariableDeclaration") jsEval(ctx, n.init);
      if (n.test) jsEval(ctx, n.test);
      if (n.update) jsEval(ctx, n.update);
      if (n.body) jsStmt(ctx, n.body);
      if (n.block) jsStmt(ctx, n.block);
      if (n.handler) jsStmt(ctx, n.handler.body);
      if (n.finalizer) jsStmt(ctx, n.finalizer);
      mergeInto(ctx, pre, snapshot(ctx));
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
function rhsHasFloatOp(n) {
  let found = false;
  const visit = (x, intWrapped = false) => {
    if (!x || typeof x !== "object" || found) return;
    if (x.kind === "cast" && (x.type === "int" || x.type === "integer")) {
      visit(x.expr, true); return; // (int) round((float) $price * 100)
    }
    if (!intWrapped && x.kind === "cast" &&
        (x.type === "float" || x.type === "double")) found = true;
    if (!intWrapped && x.kind === "call" &&
        ["floatval", "doubleval", "round", "floor", "ceil"].includes(
        (x.what?.name || "").toLowerCase())) found = true;
    if (x.type === "CallExpression" && ["parseFloat", "Number"].includes(x.callee?.name))
      found = true;
    if ((x.kind === "bin" || x.type === "BinaryExpression")) {
      const op = x.type === "BinaryExpression" ? x.operator : x.type;
      const lit = (y) => y?.kind === "number" ? Number(y.value)
        : y?.type === "Literal" && typeof y.value === "number" ? y.value : null;
      if (!intWrapped && op === "/") found = true;
      if (!intWrapped && op === "*" && [lit(x.left), lit(x.right)].some(
          (v) => v !== null && !Number.isInteger(v))) found = true;
    }
    for (const v of Object.values(x)) {
      if (Array.isArray(v)) v.forEach((c) => visit(c, intWrapped));
      else if (v && typeof v === "object") visit(v, intWrapped);
    }
  };
  visit(n);
  return found;
}
function sellBelowBuy(n) {
  // Arithmetic on a cost value that is not a provable markup.
  let bad = false;
  const visit = (x) => {
    if (!x || typeof x !== "object" || bad) return;
    if (x.kind === "bin" || x.type === "BinaryExpression") {
      const op = x.type === "BinaryExpression" ? x.operator : x.type;
      const lit = (y) => y?.kind === "number" ? Number(y.value)
        : y?.type === "Literal" && typeof y.value === "number" ? y.value : null;
      if (op === "-" || op === "/") bad = true;
      if (op === "*") {
        const k = lit(x.left) ?? lit(x.right);
        if (k === null || k < 1) bad = true; // *$k unknown, *0.9 below buy
      }
    }
    for (const v of Object.values(x)) {
      if (Array.isArray(v)) v.forEach(visit);
      else if (v && typeof v === "object") visit(v);
    }
  };
  visit(n);
  return bad;
}
function isProvableMarkup(n) {
  if (!n || (n.kind !== "bin" && n.type !== "BinaryExpression")) return false;
  const op = n.type === "BinaryExpression" ? n.operator : n.type;
  const lit = (y) => y?.kind === "number" ? Number(y.value)
    : y?.type === "Literal" && typeof y.value === "number" ? y.value : null;
  if (op === "*") { const k = lit(n.left) ?? lit(n.right); return k !== null && k >= 1; }
  if (op === "+") {
    const k = lit(n.left) ?? lit(n.right);
    return (k !== null && k > 0) || isProvableMarkup(n.left) || isProvableMarkup(n.right);
  }
  return false;
}
function moneyAssignCheck(ctx, name, rhs, taint) {
  if (!rhs) return;
  if (/(sell|retail|price)/i.test(name) && taint.has("src") && sellBelowBuy(rhs))
    report(ctx.file, line(rhs), "sell-below-buy",
      `${name} derives from supplier cost by non-markup arithmetic`);
  if (/cents/i.test(name)) {
    const v = rhs.kind === "number" ? Number(rhs.value)
      : rhs.type === "Literal" ? rhs.value : null;
    if ((typeof v === "number" && !Number.isInteger(v)) || rhsHasFloatOp(rhs))
      report(ctx.file, line(rhs), "float-money",
        `float arithmetic into ${name}; use integer cents`);
  }
}
function moneyArrayCheck(ctx, n, lang) {
  const entries = {};
  const items = lang === "php" ? (n.items || []).filter(Boolean)
    : (n.properties || []).filter((p) => p.type === "Property");
  for (const item of items) {
    const key = lang === "php"
      ? (item.key?.kind === "string" ? item.key.value : null)
      : (item.key?.name || item.key?.value);
    const val = item.value;
    const num = val?.kind === "number" ? Number(val.value)
      : val?.type === "Literal" && typeof val.value === "number" ? val.value : null;
    if (key && num !== null) entries[norm(key)] = num;
  }
  const cost = entries.suppliercost ?? entries.costprice ?? entries.wholesale ??
    entries.purchasecost ?? entries.unitcost ?? entries.vendorcost ??
    entries.costcents ?? entries.providerprice ?? entries.cost;
  const sell = entries.retailprice ?? entries.sellprice ?? entries.price ??
    entries.pricecents ?? entries.retailcents ?? entries.sellcents ??
    entries.retail;
  if (cost !== undefined && sell !== undefined && sell < cost)
    report(ctx.file, line(n), "sell-below-buy",
      `literal sell price ${sell} is below literal supplier cost ${cost}`);
}
function moneyFunctionCheck(key, fn) {
  // Any function executing a balance UPDATE, whatever its name.
  // Scoped to changed files when a changed list is given, so
  // pre-existing proof/demo functions are judged when touched;
  // a full scan with no changed list judges every function.
  if (!changed) return; // judged when its file is touched; see story
  if (!changed.has(fn.file.replace(/^\.\//, "")) &&
      !changed.has(fn.file)) return;
  const text = JSON.stringify(fn.node).toLowerCase();
  const executes = text.includes("balance") && text.includes("update") &&
    (text.includes("wpdb") || text.includes('"query"') ||
     text.includes('"exec"') || text.includes("mysqli"));
  if (!executes) return;
  // Actual claim pattern required: an idempotency insert/unique
  // claim or a claim call in the same function. A merely present
  // or unused $idempotency_key does not waive.
  const claim = /insert[^"]*idempot/.test(text) ||
    /idempot[^"]*(unique|on duplicate|claim)/.test(text) ||
    /(claim|reserve)[a-z_]*idempot|idempot[a-z_]*(claim|reserve)/.test(text);
  if (!claim)
    report(fn.file, line(fn.node), "non-idempotent-money",
      `${key.split(/[:]/).pop()}() executes a balance UPDATE with no idempotency claim in the function`);
}

// ---------- summaries to actual convergence ----------
function analyseFunction(fn, summary) {
  const ctx = newCtx(fn.file, fn.lang);
  ctx.summary = summary;
  ctx.paramNames = fn.params;
  if (fn.captures) for (const [k, v] of fn.captures) ctx.env.set(k, v);
  fn.params.forEach((p, i) => {
    if (p) ctx.env.set(p, isSensitiveName(p) ? SRC : new Set(["p" + i]));
  });
  if (fn.lang === "php") phpStmt(ctx, fn.body);
  else if (fn.body) jsStmt(ctx, fn.body);
  summary.returns = union(summary.returns, ctx.returns);
}
const summaryState = () => JSON.stringify([...summaries.entries()].sort()
  .map(([k, s]) => [k, [...s.returns].sort(), [...s.sinkParams].sort(),
    s.sinkSource, [...s.outParams.entries()].map(([i, t]) => [i, [...t].sort()])]));
function runFixpoint() {
  for (let pass = 0; pass < 60; pass++) {
    const before = summaryState();
    for (const [key, fns] of [...functions.entries()])
      for (const fn of fns) analyseFunction(fn, summaries.get(key));
    if (summaryState() === before) return true;
  }
  return false;
}
function runTopLevel() {
  for (const { file, lang, ast } of parsed) {
    const ctx = newCtx(file, lang);
    ctx.topLevel = lang === "php";
    if (lang === "php") phpStmt(ctx, ast);
    else jsStmt(ctx, ast);
  }
}
if (!runFixpoint())
  report("(gate)", 1, "fixpoint-not-converged",
    "summary analysis did not converge in 60 passes; failing closed");
runTopLevel();
// Globals/exports/captures learned at top level can taint function
// bodies (global $x, closures); re-run summaries, then top level.
if (!runFixpoint())
  report("(gate)", 1, "fixpoint-not-converged",
    "summary analysis did not converge in 60 passes; failing closed");
runTopLevel();
// A function that sinks a source and is never called in scanned
// code is still an entry point risk (hook, route, export): report.
// Call-site-guarded functions were called under a guard above and
// do not reach this branch.
for (const [key, fns] of functions) {
  const s = summaries.get(key);
  const fnCalled = fns.some((fn) => [...functions.entries()]
    .some(([k, list]) => list.includes(fn) && calledKeys.has(k)));
  if (s.sinkSource && !fnCalled)
    report(s.sinkAt?.file || fns[0].file, s.sinkAt?.line || line(fns[0].node),
      "secrecy-leak",
      `sensitive value reaches ${s.sinkAt?.what || "a sink"} in a function with no dominating admin capability guard and no guarded call site`);
  if (restCallbackKeys.has(key) && s.sinkSource)
    report(s.sinkAt?.file || fns[0].file, s.sinkAt?.line || line(fns[0].node),
      "secrecy-leak", "REST callback sinks a sensitive value");
  if (restCallbackKeys.has(key) && s.returns.has("src"))
    report(fns[0].file, line(fns[0].node), "secrecy-leak",
      "REST callback returns a sensitive value");
  for (const fn of fns) moneyFunctionCheck(key, fn);
}
// Money-path and gate-dependency changes need policy approval
// (reviewer + security PASS on exact head). Existing forbidden-path
// behaviour in sabotage_suite.py is untouched.
if (changed && !policyApproved)
  for (const f of changed) {
    const base = f.split("/").pop();
    if (["package.json", "package-lock.json", "composer.json",
         "composer.lock"].includes(base) ||
        (MONEY_PATH.test(f) &&
         /\.(php|inc|phtml|js|mjs|cjs|jsx|sql|json|ya?ml|xml|sh|py)$/.test(f)))
      report(f, 1, "money-path-needs-policy",
        "money/supplier/schema/config or gate-dependency path changed without policy-approved label");
  }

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
