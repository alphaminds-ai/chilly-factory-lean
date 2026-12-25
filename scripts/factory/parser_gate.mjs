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
  "providerprice", "vendorprice", "apikey", "accesskey", "supplierkey", "providerkey", "vendorkey", "secret", "password", "passwd",
  "dbpass", "dbpassword", "databasepassword", "authsalt", "secureauthkey",
  "authkey", "loggedinkey", "noncekey", "authorization", "billingemail",
  "qrcode",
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
const PHP_EXT = [".php", ".php5", ".php7", ".phps", ".inc", ".phtml"];
const JS_EXT = [".js", ".mjs", ".cjs", ".jsx"];
function collect(path, out) {
  let st;
  try { st = statSync(path); } catch { return; }
  if (st.isDirectory()) {
    for (const e of readdirSync(path).sort()) {
      if (["node_modules", "vendor", ".git"].includes(e)) continue;
      collect(join(path, e), out);
    }
  } else if ([...PHP_EXT, ...JS_EXT].includes(extname(path).toLowerCase())) out.push(path);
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
    if (PHP_EXT.includes(extname(file).toLowerCase()))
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
    const ext = extname(f.replace(/["']+$/, "")).toLowerCase();
    const base = f.split("/").pop().toLowerCase();
    // Executable/config files this gate cannot parse fail closed
    // unless policy-approved (reviewer + security inspected them):
    // TypeScript, Python, shell, server and npm config.
    const unscannable = [".ts", ".tsx", ".mts", ".cts", ".py", ".sh",
      ".bash", ".zsh", ".html", ".htm"].includes(ext) ||
      [".htaccess", ".npmrc", ".env"].includes(base);
    if (existsSync(f) && unscannable && !policyApproved)
      report(f, 1, "unscanned-executable",
        "changed executable/config file this gate cannot parse (TypeScript/Python/shell/server/npm config); needs policy-approved inspection");
    else if ([...PHP_EXT, ...JS_EXT].includes(ext) &&
        existsSync(f) && !scanned.has(f.replace(/^\.\//, "")))
      report(f, 1, "unscanned-executable",
        "changed executable file was not scanned (vendor/node_modules or outside scan roots)");
  }
}

// ---------- function index: key -> [fn] (collisions union) ----------
const functions = new Map();
const summaries = new Map();
const calledKeys = new Set();
const restCallbackKeys = new Set();
function registerFunction(key, fn) {
  if (!functions.has(key)) functions.set(key, []);
  const existing = functions.get(key).find((f) => f.node === fn.node && f.file === fn.file);
  if (existing) {
    // Closure re-created on a later pass/scope: captures union,
    // never shrink (by-reference and reassigned captures).
    if (fn.captures) {
      existing.captures = existing.captures || new Map();
      for (const [k, v] of fn.captures)
        existing.captures.set(k, union(existing.captures.get(k) || [], v));
    }
    if (fn.captureRefs) existing.captureRefs =
      new Set([...(existing.captureRefs || []), ...fn.captureRefs]);
  } else functions.get(key).push(fn);
  if (!summaries.has(key))
    summaries.set(key, { returns: new Set(), sinkParams: new Set(),
      sinkLabels: new Set(), sinkSource: false, sinkAt: null,
      outParams: new Map(), returnCb: new Set() });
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
      if ((n.kind === "class" || n.kind === "trait" || n.kind === "interface") &&
          Array.isArray(n.body))
        for (const m of n.body)
          if (m.kind === "method" && m.name?.name) {
            const fn = { params: m.arguments.map((a) => a.name?.name),
              byref: m.arguments.map((a) => !!a.byref), body: m.body, file, lang, node: m };
            if (n.name?.name)
              registerFunction(`php:${n.name.name.toLowerCase()}::${m.name.name.toLowerCase()}`, fn);
            registerFunction("phpmethod:" + m.name.name.toLowerCase(), fn);
          }
    });
  } else {
    walkJs(ast, (n) => {
      if (n.type === "FunctionDeclaration" && n.id)
        registerFunction("js:" + n.id.name,
          { params: n.params.map((p) => p.name), body: n.body, file, lang, node: n });
      if (n.type === "MethodDefinition" && (n.key?.name || n.key?.value))
        registerFunction("jsmethod:" + (n.key.name || n.key.value),
          { params: n.value.params.map((p) => p.name), body: n.value.body, file, lang, node: n.value });
      if (n.type === "Property" && n.value?.type === "FunctionExpression" &&
          (n.key?.name || n.key?.value))
        registerFunction("jsmethod:" + (n.key.name || n.key.value),
          { params: n.value.params.map((p) => p.name), body: n.value.body, file, lang, node: n.value });
    });
  }
}

// ---------- shared state ----------
const globalEnv = new Map(), globalCb = new Map(), globalSuper = new Map();
const propEnv = new Map();   // property name -> taint (object mutation)
const staticEnv = new Map(); // Class::prop -> taint
const exportedEnv = new Map(); // JS exported name -> taint
const varClass = new Map(); // PHP $var -> Set of class names from new
const globalKeyCb = new Map(); // container key -> Set of callback keys
const exportedCb = new Map(); // JS exported name -> Set of callback keys
const phpUseAlias = new Map(); // file -> Map alias -> full function name
for (const { file, lang, ast } of parsed) {
  if (lang !== "php") continue;
  const m = new Map();
  walkPhp(ast, (n) => {
    if (n.kind === "usegroup" && n.type === "function")
      for (const item of n.items || []) {
        const full = String(item.name || "").replace(/^\\/, "").toLowerCase();
        const alias = (item.alias?.name || full.split("\\").pop() || "").toLowerCase();
        if (full && alias) m.set(alias, full);
      }
  });
  phpUseAlias.set(file, m);
}
const asSet = (v) => v instanceof Set ? v : v ? new Set([v]) : new Set();
function sink(ctx, node, taint, what) {
  if (!taint.size || ctx.guarded) return;
  if (ctx.summary) {
    for (const t of taint) {
      if (t === "src") {
        ctx.summary.sinkSource = true;
        ctx.summary.sinkAt = ctx.summary.sinkAt ||
          { file: ctx.file, line: line(node), what };
      } else if (ctx.ownLabels?.has(t))
        ctx.summary.sinkParams.add(ctx.ownLabels.get(t));
      else ctx.summary.sinkLabels.add(t); // captured outer parameter
    }
  } else if (taint.has("src")) {
    report(ctx.file, line(node), "secrecy-leak", `sensitive value reaches ${what}`);
  }
}
const ownLabelIndex = (key, t) => {
  const prefix = "p@" + key + "@";
  return t.startsWith(prefix) ? Number(t.slice(prefix.length)) : null;
};
function resolveLabels(key, labels, argTaints) {
  let out = new Set();
  for (const t of labels) {
    if (t === "src") out = union(out, SRC);
    else {
      const i = ownLabelIndex(key, t);
      out = i === null ? union(out, [t]) : union(out, argTaints[i] || []);
    }
  }
  return out;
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
  if (s.sinkLabels.size)
    sink(ctx, node, resolveLabels(key, s.sinkLabels, argTaints),
      `${what} (captured value is sunk inside the callee)`);
  // Out-parameters: callee assigns taint into a by-ref parameter.
  if (argNodes) for (const [i, t] of s.outParams) {
    const a = argNodes[i];
    const name = a?.kind === "variable" ? a.name : a?.type === "Identifier" ? a.name : null;
    if (name && typeof name === "string") {
      const mapped = resolveLabels(key, t, argTaints);
      ctx.env.set(name, union(ctx.env.get(name) || [], mapped));
      if (ctx.topLevel) globalEnv.set(name, ctx.env.get(name));
    }
  }
  // Returned closures: instantiate their captured labels with the
  // actual arguments so a later call sinks the real value.
  ctx.lastCallCb = new Set(s.returnCb);
  for (const cbKey of s.returnCb) {
    const cs = summaries.get(cbKey);
    if (!cs) continue;
    const resolved = resolveLabels(key, cs.sinkLabels, argTaints);
    if (resolved.has("src")) {
      cs.sinkSource = true;
      cs.sinkAt = cs.sinkAt || { file: ctx.file, line: line(node), what };
    }
    for (const t of resolved) if (t !== "src") cs.sinkLabels.add(t);
    for (const fn of functions.get(cbKey) || [])
      if (fn.captures) for (const [k, v] of fn.captures)
        fn.captures.set(k, union(v, resolveLabels(key, v, argTaints)));
  }
  return resolveLabels(key, s.returns, argTaints);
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
const CTX_MAPS = ["env", "keyEnv", "cbEnv", "keyCb", "classEnv",
  "superAlias", "numEnv"];
const CTX_SETS = ["consoleAlias", "consoleMethod", "docAlias", "windowAlias"];
const jsPropName = (member) => {
  if (!member) return null;
  if (member.computed) {
    const v = constStringJs(member.property);
    if (v !== null) return v;
    return member.property?.type === "Literal"
      ? String(member.property.value) : null;
  }
  return member.property?.name ||
    (member.property?.type === "Literal" ? String(member.property.value) : null);
};
function snapshot(ctx) {
  const snap = {};
  for (const k of CTX_MAPS) snap[k] = new Map(ctx[k]);
  for (const k of CTX_SETS) snap[k] = new Set(ctx[k]);
  return snap;
}
function restore(ctx, snap) {
  for (const k of CTX_MAPS) {
    ctx[k].clear();
    for (const [a, b] of snap[k]) ctx[k].set(a, b);
  }
  for (const k of CTX_SETS) {
    ctx[k].clear();
    for (const a of snap[k]) ctx[k].add(a);
  }
}
function mergeInto(ctx, a, b) {
  // Branch join: union every identity/taint set, never erase.
  const mergeMap = (x, y) => {
    const out = new Map(x);
    for (const [k, v] of y)
      out.set(k, v instanceof Set ? union(out.get(k) || [], v) : (out.get(k) ?? v));
    return out;
  };
  const snap = {};
  for (const k of CTX_MAPS) snap[k] = mergeMap(a[k], b[k]);
  for (const k of CTX_SETS) snap[k] = new Set([...a[k], ...b[k]]);
  restore(ctx, snap);
}
function newCtx(file, lang) {
  return { file, lang, env: new Map(), keyEnv: new Map(), cbEnv: new Map(),
    keyCb: new Map(), classEnv: new Map(), numEnv: new Map(),
    superAlias: new Map(), consoleAlias: new Set(["console"]),
    consoleMethod: new Set(), docAlias: new Set(["document"]),
    windowAlias: new Set(["window", "globalThis", "self"]),
    guarded: false, summary: null, ownLabels: new Map(),
    returns: new Set(), returnCb: new Set(), topLevel: false,
    lastClosure: null, lastCallCb: new Set(),
    globalVars: new Set(), extracted: null, paramNames: [] };
}

// ---------- PHP ----------
const SUPERGLOBALS = ["_COOKIE", "_SERVER", "_SESSION", "_ENV",
  "_GET", "_POST", "_REQUEST", "_FILES", "GLOBALS"];
const PHP_SINK_FUNCS = new Set([
  "printf", "vprintf", "error_log", "syslog", "wp_mail", "mail",
  "wp_send_json", "wp_send_json_success", "wp_send_json_error",
  "wp_die", "header", "trigger_error", "setcookie", "fwrite",
  "wp_redirect", "wp_safe_redirect",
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
    return /(auth|cookie|php_auth)/i.test(key) ||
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
  if (n.kind === "variable" && typeof n.name === "string") {
    const set = union(ctx.cbEnv.get(n.name) || [], globalCb.get(n.name) || []);
    return set.size ? [...set][0] : null;
  }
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
  // By-reference captures see the variable's current value.
  for (const fn of functions.get(key) || [])
    if (fn.captureRefs && fn.captures)
      for (const name of fn.captureRefs)
        fn.captures.set(name, union(fn.captures.get(name) || [],
          phpVarTaint(ctx, name)));
  return callSummary(ctx, node, key, argTaints, "callback", argNodes);
}
function phpCallbackKeys(ctx, n) {
  if (!n) return new Set();
  if (n.kind === "closure" || n.kind === "arrowfunc") {
    phpEval(ctx, n);
    const k = ctx.lastClosure; ctx.lastClosure = null;
    return k ? new Set([k]) : new Set();
  }
  if (n.kind === "variable" && typeof n.name === "string")
    return union(ctx.cbEnv.get(n.name) || [], globalCb.get(n.name) || []);
  if (n.kind === "call" && (n.arguments || []).some(
      (a) => a.kind === "variadicplaceholder")) {
    const name = (n.what?.name || "").toLowerCase().replace(/^\\/, "");
    const short = name.split("\\").pop();
    if (PHP_SINK_FUNCS.has(short)) return new Set(["sink:" + short]);
    const alias = phpUseAlias.get(ctx.file)?.get(short);
    return new Set(["php:" + (alias || name)]);
  }
  if (n.kind === "offsetlookup" || n.kind === "propertylookup") {
    const key = n.offset?.kind === "string" ? n.offset.value
      : n.offset?.kind === "number" ? String(n.offset.value)
      : n.offset?.name || null;
    const base = n.what?.kind === "variable" ? n.what.name : null;
    if (base && key !== null)
      return union(ctx.keyCb.get(base + "\0" + key) || [],
        globalKeyCb.get(base + "\0" + key) || []);
    if (key) return asSet(globalKeyCb.get("\0" + key));
    return new Set();
  }
  const one = resolvePhpCallback(ctx, n);
  return one ? new Set([one]) : new Set();
}
function invokePhpCallbacks(ctx, node, keys, argTaints, argNodes) {
  if (!keys || !keys.size) return null;
  let out = null;
  for (const key of keys) {
    const via = invokePhpCallback(ctx, node, key, argTaints, argNodes);
    if (via) out = union(out || [], via);
  }
  return out;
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
        if (what.name === "GLOBALS" && key)
          return SUPERGLOBALS.includes(key) ? SRC : phpVarTaint(ctx, key);
        return superOffsetTaint(what.name, key);
      }
      if (what.kind === "offsetlookup" && what.what?.kind === "variable" &&
          what.what.name === "GLOBALS") {
        const inner = what.offset?.kind === "string" ? what.offset.value : null;
        if (inner && SUPERGLOBALS.includes(inner))
          return superOffsetTaint(inner, key);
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
      if (["&&", "||", "and", "or"].includes(n.type)) {
        // Short-circuit: right side may not run, join unions both.
        const l = phpEval(ctx, n.left);
        const pre = snapshot(ctx);
        const r = phpEval(ctx, n.right);
        mergeInto(ctx, pre, snapshot(ctx));
        return new Set();
      }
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
      const pre = snapshot(ctx);
      const trueT = n.trueExpr
        ? (pol === "pos" ? (phpEval({ ...ctx, guarded: true }, n.trueExpr), new Set())
                         : phpEval(ctx, n.trueExpr))
        : phpEval(ctx, n.test);
      const thenSnap = snapshot(ctx);
      restore(ctx, snapshot({ ...ctx, ...pre }));
      const falseT = pol === "neg"
        ? (phpEval({ ...ctx, guarded: true }, n.falseExpr), new Set())
        : phpEval(ctx, n.falseExpr);
      mergeInto(ctx, thenSnap, snapshot(ctx));
      return union(trueT, falseT);
    }
    case "yield": case "yieldfrom": {
      const t = n.value ? phpEval(ctx, n.value) : new Set();
      for (const label of t) ctx.returns.add(label);
      return new Set();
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
      const ctorKey = cls && functions.has(`php:${cls.toLowerCase()}::__construct`)
        ? `php:${cls.toLowerCase()}::__construct` : "phpmethod:__construct";
      const via = callSummary(ctx, n, ctorKey, argTaints,
        "__construct()", n.arguments || []);
      return union(via || [], ...argTaints);
    }
    case "call": return phpCall(ctx, n);
    case "closure": case "arrowfunc": {
      const key = "closure:" + ctx.file + ":" + line(n) + ":" +
        (n.loc?.start?.column || 0);
      const captures = new Map();
      const captureRefs = new Set();
      for (const u of n.uses || []) {
        const nm = u.name?.name || u.name;
        if (nm) {
          captures.set(nm, phpVarTaint(ctx, nm));
          if (u.byref) captureRefs.add(nm);
        }
      }
      for (const [k, v] of ctx.env) if (!captures.has(k)) captures.set(k, v);
      const isNewPhpClosure = !functions.has(key);
      registerFunction(key, {
        params: n.arguments.map((a) => a.name?.name),
        byref: n.arguments.map((a) => !!a.byref),
        body: n.kind === "arrowfunc" ? [{ kind: "return", expr: n.body, loc: n.loc }] : n.body,
        file: ctx.file, lang: "php", node: n, captures, captureRefs,
      });
      if (isNewPhpClosure)
        for (const fn of functions.get(key))
          analyseFunction(key, fn, summaries.get(key));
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
  const cbs = phpCallbackKeys(ctx, n.right);
  for (const k of ctx.lastCallCb || []) cbs.add(k);
  ctx.lastClosure = null; ctx.lastCallCb = new Set();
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
    if (n.operator === "=") {
      if (cbs.size) {
        ctx.cbEnv.set(left.name, cbs);
        if (ctx.topLevel) globalCb.set(left.name, union(globalCb.get(left.name) || [], cbs));
      } else ctx.cbEnv.delete(left.name);
      if (n.right.kind === "new")
        ctx.classEnv.set(left.name, new Set([
          (n.right.what?.name || "").toLowerCase()]));
      else if (n.right.kind === "variable" && typeof n.right.name === "string" &&
               (ctx.classEnv.has(n.right.name) || varClass.has(n.right.name)))
        ctx.classEnv.set(left.name,
          union(ctx.classEnv.get(n.right.name) || [], varClass.get(n.right.name) || []));
      else ctx.classEnv.delete(left.name);
      if (ctx.topLevel && ctx.classEnv.has(left.name))
        varClass.set(left.name, union(varClass.get(left.name) || [],
          ctx.classEnv.get(left.name)));
      const lit = n.right.kind === "number" ? Number(n.right.value) : null;
      if (lit !== null && Number.isFinite(lit)) {
        ctx.numEnv.set(left.name, new Set([lit]));
        moneyLiteralPairCheck(ctx, n);
      } else ctx.numEnv.delete(left.name);
    }
    if (n.right.kind === "array")
      n.right.items.filter(Boolean).forEach((item, i) => {
        const k = item.key?.kind === "string" ? item.key.value
          : item.key?.kind === "number" ? String(item.key.value) : String(i);
        ctx.keyEnv.set(left.name + "\0" + k, phpEval(ctx, item.value));
        const itemCbs = phpCallbackKeys(ctx, item.value);
        if (itemCbs.size) {
          ctx.keyCb.set(left.name + "\0" + k, itemCbs);
          globalKeyCb.set(left.name + "\0" + k,
            union(globalKeyCb.get(left.name + "\0" + k) || [], itemCbs));
          globalKeyCb.set("\0" + k,
            union(globalKeyCb.get("\0" + k) || [], itemCbs));
        }
      });
    moneyAssignCheck(ctx, left.name, n.right, right);
  } else if (left.kind === "offsetlookup" || left.kind === "propertylookup" ||
             left.kind === "staticlookup") {
    const name = left.offset?.name || constStringPhp(left.offset) ||
      (left.offset?.kind === "number" ? String(left.offset.value) : null);
    if (name !== null && cbs.size) {
      if (left.what?.kind === "variable" && typeof left.what.name === "string") {
        ctx.keyCb.set(left.what.name + "\0" + name, cbs);
        globalKeyCb.set(left.what.name + "\0" + name,
          union(globalKeyCb.get(left.what.name + "\0" + name) || [], cbs));
      }
      globalKeyCb.set("\0" + name,
        union(globalKeyCb.get("\0" + name) || [], cbs));
    }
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
      if (v.kind === "variable" && typeof v.name === "string") {
        setVar(v.name, t);
        if (k && n.right.kind === "variable" && typeof n.right.name === "string") {
          const kc = union(ctx.keyCb.get(n.right.name + "\0" + k) || [],
            globalKeyCb.get(n.right.name + "\0" + k) || []);
          if (kc.size) ctx.cbEnv.set(v.name, kc);
        }
      }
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
  if (what.kind === "offsetlookup") { // $a[0](...) container closure
    const argTaints = args.map((a) => phpEval(ctx, a));
    const keys = phpCallbackKeys(ctx, what);
    const via = invokePhpCallbacks(ctx, n, keys, argTaints, args);
    if (via) return via;
    return union(phpEval(ctx, what), ...argTaints);
  }
  if (what.kind === "call" && (what.arguments || []).some(
      (a) => a.kind === "variadicplaceholder")) { // error_log(...)(...)
    const argTaints = args.map((a) => phpEval(ctx, a));
    const via = invokePhpCallbacks(ctx, n, phpCallbackKeys(ctx, what),
      argTaints, args);
    if (via) return via;
    return union(...argTaints);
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
    // Container-held closure property: $o->f(...)
    const propCbs = phpCallbackKeys(ctx, what);
    if (propCbs.size) {
      const viaCb = invokePhpCallbacks(ctx, n, propCbs, argTaints, args);
      if (viaCb) return viaCb;
    }
    const classes = what.kind === "staticlookup"
      ? new Set([what.what?.name?.toLowerCase()].filter(Boolean))
      : what.what?.kind === "variable"
        ? union(ctx.classEnv.get(what.what.name) || [],
            varClass.get(what.what.name) || [])
        : new Set();
    let via = null, matched = false;
    for (const cls of classes) {
      if (cls && functions.has(`php:${cls}::${method}`)) {
        matched = true;
        const r = callSummary(ctx, n, `php:${cls}::${method}`,
          argTaints, `${method}()`, args);
        if (r) via = union(via || [], r);
      }
    }
    if (!matched || !classes.size || [...classes].some((c) => !c)) {
      const r = callSummary(ctx, n, "phpmethod:" + method,
        argTaints, `${method}()`, args);
      if (r) via = union(via || [], r);
    }
    if (via) return via;
    if (isSensitiveName(method)) return SRC;
    return union(objTaint, ...argTaints);
  }
  if (what.kind === "variable" && typeof what.name === "string") {
    const argTaints = args.map((a) => phpEval(ctx, a));
    const via = invokePhpCallbacks(ctx, n, phpCallbackKeys(ctx, what),
      argTaints, args);
    if (via) return via;
    return union(phpVarTaint(ctx, what.name), ...argTaints);
  }
  const name = (what.name || "").toLowerCase().replace(/^\\/, "");
  const short = name.split("\\").pop();
  const argTaints = args.map((a) => phpEval(ctx, a));
  if (short === "call_user_func" || short === "call_user_func_array") {
    const keys = phpCallbackKeys(ctx, args[0]);
    const rest = short === "call_user_func_array" && args[1]?.kind === "array"
      ? args[1].items.filter(Boolean).map((i) => phpEval(ctx, i.value))
      : argTaints.slice(1);
    const restNodes = short === "call_user_func_array" ? [] : args.slice(1);
    const via = invokePhpCallbacks(ctx, n, keys, rest, restNodes);
    if (via) return via;
    return union(...rest);
  }
  if (["array_map", "array_filter", "usort", "uasort", "uksort",
       "array_walk", "array_reduce"].includes(short)) {
    const keys = phpCallbackKeys(ctx, args[0]);
    const elem = argTaints[1] || new Set();
    const via = invokePhpCallbacks(ctx, n, keys, [elem, elem], []);
    if (via) return via;
    return union(...argTaints);
  }
  if (["add_action", "add_filter"].includes(short)) {
    invokePhpCallbacks(ctx, n, phpCallbackKeys(ctx, args[1]),
      [new Set(), new Set()], []);
    return new Set();
  }
  if (["register_shutdown_function", "register_tick_function"].includes(short)) {
    invokePhpCallbacks(ctx, n, phpCallbackKeys(ctx, args[0]),
      argTaints.slice(1), args.slice(1));
    return new Set();
  }
  if (short === "register_rest_route") {
    walkPhp(args[2] || {}, (x) => {
      if (x.kind === "entry" || (x.key && x.value)) {
        const k = x.key?.kind === "string" ? x.key.value : null;
        if (k === "callback")
          for (const key of phpCallbackKeys(ctx, x.value)) {
            restCallbackKeys.add(key); calledKeys.add(key);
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
  if (short === "filter_input" || short === "filter_input_array") {
    const type = args[0]?.name || "";
    if (/INPUT_COOKIE|INPUT_SESSION/.test(type)) return SRC;
    if (isSensitiveName(constStringPhp(args[1]))) return SRC;
    return new Set();
  }
  if (["preg_match", "preg_match_all"].includes(short)) {
    const out = args[2];
    if (out?.kind === "variable" && typeof out.name === "string")
      ctx.env.set(out.name, union(ctx.env.get(out.name) || [],
        argTaints[1] || []));
    return new Set();
  }
  if (["parse_str", "mb_parse_str"].includes(short)) {
    const out = args[1];
    if (out?.kind === "variable" && typeof out.name === "string")
      ctx.env.set(out.name, union(ctx.env.get(out.name) || [],
        argTaints[0] || []));
    return new Set();
  }
  if (short === "compact") {
    let t = new Set();
    for (const a of args) {
      const names = a.kind === "array"
        ? a.items.filter(Boolean).map((i) => constStringPhp(i.value))
        : [constStringPhp(a)];
      for (const nm of names) if (nm) t = union(t, phpVarTaint(ctx, nm));
    }
    return t;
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
  if ((short === "get_option" || short === "get_site_option" ||
       short === "get_network_option" || short === "get_transient" ||
       short === "get_site_transient" || short === "getenv" ||
       short === "constant") &&
      isSensitiveName(constStringPhp(args[0]))) return SRC;
  if (/^get_(post|user|term|comment|order)_meta$/.test(short) &&
      isSensitiveName(constStringPhp(args[1]))) return SRC;
  if (short === "getallheaders" || short === "apache_request_headers")
    return SRC; // header bag incl Authorization/Cookie
  if (short === "floatval" || short === "doubleval") {
    if (argTaints[0]?.has("src"))
      report(ctx.file, line(n), "float-money", `${short}() on a sensitive money value`);
    return argTaints[0] || new Set();
  }
  const alias = !name.includes("\\")
    ? phpUseAlias.get(ctx.file)?.get(short) : null;
  const via = (alias ? callSummary(ctx, n, "php:" + alias, argTaints, `${short}()`, args) : null) ??
    callSummary(ctx, n, "php:" + name, argTaints, `${short}()`, args) ??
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
        isExitStmt(s.body))
      guarded = true; // non-admin path exits; fallthrough is admin
    if (s.kind === "if" && capPolarity(s.test) === "pos" &&
        s.alternate && isExitStmt(s.alternate))
      guarded = true; // if (cap) {} else { return; } echo ...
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
      if (n.expr) {
        for (const t of phpEval(ctx, n.expr)) ctx.returns.add(t);
        for (const k of phpCallbackKeys(ctx, n.expr)) ctx.returnCb.add(k);
        for (const k of ctx.lastCallCb || []) ctx.returnCb.add(k);
        ctx.lastCallCb = new Set();
      }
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
    case "switch": {
      phpEval(ctx, n.test);
      const pre = snapshot(ctx);
      let joined = pre;
      for (const c of n.body?.children || []) {
        restore(ctx, snapshot({ ...ctx, ...pre }));
        if (c.test) phpEval(ctx, c.test);
        phpStmt(ctx, c.body);
        const caseSnap = snapshot(ctx);
        restore(ctx, snapshot({ ...ctx, ...joined }));
        mergeInto(ctx, joined, caseSnap);
        joined = snapshot(ctx);
      }
      restore(ctx, snapshot({ ...ctx, ...joined }));
      return;
    }
    case "while": case "do": case "for": case "try": {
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
  if (n?.type !== "MemberExpression") return false;
  if (n.object.type === "Identifier" && ctx.consoleAlias.has(n.object.name))
    return true;
  // window.console.log / globalThis.console.log
  const objProp = n.object.type === "MemberExpression"
    ? jsPropName(n.object) : null;
  return objProp === "console" && n.object.object.type === "Identifier" &&
    ctx.windowAlias.has(n.object.object.name);
}
function isConsoleObject(ctx, n) {
  if (!n) return false;
  if (n.type === "Identifier") return ctx.consoleAlias.has(n.name);
  if (n.type === "MemberExpression") {
    const prop = jsPropName(n);
    return prop === "console" && n.object.type === "Identifier" &&
      ctx.windowAlias.has(n.object.name);
  }
  return false;
}
function isDocumentObject(ctx, n) {
  if (!n) return false;
  if (n.type === "Identifier") return ctx.docAlias.has(n.name);
  if (n.type === "MemberExpression") {
    const prop = jsPropName(n);
    return prop === "document" && n.object.type === "Identifier" &&
      ctx.windowAlias.has(n.object.name);
  }
  return false;
}
function jsCallbackKeys(ctx, n) {
  if (!n) return new Set();
  if (n.type === "Identifier") {
    const set = union(ctx.cbEnv.get(n.name) || [],
      exportedCb.get(n.name) || []);
    if (functions.has("js:" + n.name)) set.add("js:" + n.name);
    return set;
  }
  if (n.type === "ArrowFunctionExpression" || n.type === "FunctionExpression") {
    jsEval(ctx, n);
    const k = ctx.lastClosure; ctx.lastClosure = null;
    return k ? new Set([k]) : new Set();
  }
  if (n.type === "MemberExpression") {
    const prop = jsPropName(n);
    const base = n.object.type === "Identifier" ? n.object.name : null;
    let set = new Set();
    if (base && prop !== null)
      set = union(ctx.keyCb.get(base + "\0" + prop) || [],
        globalKeyCb.get(base + "\0" + prop) || []);
    if (!set.size && prop !== null)
      set = union(globalKeyCb.get("\0" + prop) || []);
    if (!set.size && prop && functions.has("jsmethod:" + prop))
      set.add("jsmethod:" + prop);
    return set;
  }
  return new Set();
}
function invokeJsCallbacks(ctx, node, keys, argTaints, argNodes) {
  if (!keys || !keys.size) return null;
  let out = null;
  for (const key of keys) {
    // JS closures capture by reference: refresh from caller scope.
    for (const fn of functions.get(key) || [])
      if (fn.captures)
        for (const [name, t] of fn.captures)
          if (ctx.env.has(name))
            fn.captures.set(name, union(t, ctx.env.get(name)));
    const via = callSummary(ctx, node, key, argTaints, "callback", argNodes);
    if (via) out = union(out || [], via);
  }
  return out;
}
function recordJsContainer(ctx, name, node) {
  if (!node) return;
  const entries = node.type === "ObjectExpression"
    ? node.properties.filter((x) => x.type === "Property")
        .map((x) => [String(x.key.name || x.key.value), x.value])
    : node.type === "ArrayExpression"
      ? node.elements.map((e, i) => [String(i), e]).filter(([, e]) => e)
      : [];
  for (const [k, v] of entries) {
    ctx.keyEnv.set(name + "\0" + k, jsEval(ctx, v));
    const cbs = jsCallbackKeys(ctx, v);
    if (cbs.size) {
      ctx.keyCb.set(name + "\0" + k, cbs);
      globalKeyCb.set(name + "\0" + k,
        union(globalKeyCb.get(name + "\0" + k) || [], cbs));
      globalKeyCb.set("\0" + k,
        union(globalKeyCb.get("\0" + k) || [], cbs));
    }
  }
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
      const prop = jsPropName(n);
      if (prop === "cookie" && isDocumentObject(ctx, n.object)) return SRC;
      if (prop && summaries.has("jsmethod:" + prop) &&
          summaries.get("jsmethod:" + prop).returns.has("src") &&
          !ctx.keyEnv.has((n.object.name || "") + "\0" + prop))
        return SRC; // getter returning a sensitive value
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
    case "LogicalExpression": {
      const l = jsEval(ctx, n.left);
      const pre = snapshot(ctx);
      const r = jsEval(ctx, n.right);
      mergeInto(ctx, pre, snapshot(ctx)); // right may not run
      return union(l, r);
    }
    case "UnaryExpression": {
      const t = jsEval(ctx, n.argument);
      return n.operator === "!" || n.operator === "typeof" ? new Set() : t;
    }
    case "ConditionalExpression": {
      jsEval(ctx, n.test);
      const pre = snapshot(ctx);
      const a = jsEval(ctx, n.consequent);
      const thenSnap = snapshot(ctx);
      restore(ctx, snapshot({ ...ctx, ...pre }));
      const b = jsEval(ctx, n.alternate);
      mergeInto(ctx, thenSnap, snapshot(ctx));
      return union(a, b);
    }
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
      const via = callSummary(ctx, n, "jsmethod:constructor",
        argTaints, "constructor()", n.arguments);
      return union(via || [], ...argTaints);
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
        for (const fn of functions.get(key))
          analyseFunction(key, fn, summaries.get(key));
      ctx.lastClosure = key;
      return new Set();
    }
    case "AwaitExpression":
      return jsEval(ctx, n.argument);
    case "YieldExpression": {
      const t = n.argument ? jsEval(ctx, n.argument) : new Set();
      for (const label of t) ctx.returns.add(label);
      return new Set();
    }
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
  if (isConsoleObject(ctx, rhs)) ctx.consoleAlias.add(name);
  if (isDocumentObject(ctx, rhs)) ctx.docAlias.add(name);
  if (rhs.type === "Identifier" && ctx.windowAlias.has(rhs.name))
    ctx.windowAlias.add(name);
  if (isConsoleMember(ctx, rhs)) ctx.consoleMethod.add(name);
  if (rhs.type === "CallExpression" && rhs.callee.type === "MemberExpression" &&
      (rhs.callee.computed ? constStringJs(rhs.callee.property)
                           : rhs.callee.property.name) === "bind" &&
      isConsoleMember(ctx, rhs.callee.object))
    ctx.consoleMethod.add(name); // console.log.bind(console)
}
function jsAssign(ctx, n) {
  const right = jsEval(ctx, n.right);
  const cbs = jsCallbackKeys(ctx, n.right);
  for (const k of ctx.lastCallCb || []) cbs.add(k);
  ctx.lastClosure = null; ctx.lastCallCb = new Set();
  if (n.left.type === "Identifier") {
    if (n.left.name === "location")
      sink(ctx, n, right, "navigation via location assignment");
    ctx.env.set(n.left.name, n.operator === "=" &&
      /(sell|retail|price)/i.test(n.left.name) && isProvableMarkup(n.right)
      ? new Set()
      : n.operator === "=" ? right : union(jsVarTaint(ctx, n.left.name), right));
    if (n.operator === "=") {
      ctx.consoleAlias.delete(n.left.name);
      ctx.consoleMethod.delete(n.left.name);
      ctx.docAlias.delete(n.left.name);
      if (cbs.size) ctx.cbEnv.set(n.left.name, cbs);
      else ctx.cbEnv.delete(n.left.name);
      const lit = n.right.type === "Literal" && typeof n.right.value === "number"
        ? n.right.value : null;
      if (lit !== null) {
        ctx.numEnv.set(n.left.name, new Set([lit]));
        moneyLiteralPairCheck(ctx, n);
      } else ctx.numEnv.delete(n.left.name);
      recordJsContainer(ctx, n.left.name, n.right);
    }
    noteConsoleBinding(ctx, n.left.name, n.right);
    moneyAssignCheck(ctx, n.left.name, n.right, right);
  } else if (n.left.type === "MemberExpression") {
    const prop = jsPropName(n.left);
    const objProp = n.left.object.type === "MemberExpression"
      ? (n.left.object.computed ? constStringJs(n.left.object.property)
                                : n.left.object.property.name) : null;
    if (["innerHTML", "outerHTML", "textContent", "innerText"].includes(prop))
      sink(ctx, n, right, `DOM insertion via .${prop}`);
    if (objProp === "dataset") sink(ctx, n, right, "DOM insertion via dataset");
    if (prop === "href" && (n.left.object.name === "location" || objProp === "location"))
      sink(ctx, n, right, "navigation via location.href");
    if (prop === "location" && n.left.object.type === "Identifier" &&
        ctx.windowAlias.has(n.left.object.name))
      sink(ctx, n, right, "navigation via window.location assignment");
    if (prop !== null && prop !== undefined) propEnv.set(prop, n.operator === "=" ? right
      : union(propEnv.get(prop) || [], right));
    if (n.left.object.type === "Identifier" && prop !== null && prop !== undefined) {
      ctx.keyEnv.set(n.left.object.name + "\0" + prop, right);
      // Container mutation taints the container itself.
      ctx.env.set(n.left.object.name,
        union(jsVarTaint(ctx, n.left.object.name), right));
      if (cbs.size) {
        ctx.keyCb.set(n.left.object.name + "\0" + prop, cbs);
        globalKeyCb.set(n.left.object.name + "\0" + prop,
          union(globalKeyCb.get(n.left.object.name + "\0" + prop) || [], cbs));
        globalKeyCb.set("\0" + prop,
          union(globalKeyCb.get("\0" + prop) || [], cbs));
      }
    }
    jsEval(ctx, n.left.object);
  } else if (n.left.type === "ObjectPattern" || n.left.type === "ArrayPattern") {
    if (isConsoleObject(ctx, n.right) && n.left.type === "ObjectPattern")
      for (const prop of n.left.properties)
        if (prop.value.type === "Identifier")
          ctx.consoleMethod.add(prop.value.name);
    bindPattern(ctx, n.left, right, n.right);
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
      if (srcNode?.type === "Identifier" && key &&
          p.value.type === "Identifier") {
        const kc = union(ctx.keyCb.get(srcNode.name + "\0" + key) || [],
          globalKeyCb.get(srcNode.name + "\0" + key) || []);
        if (kc.size) ctx.cbEnv.set(p.value.name, kc);
      }
    }
  else if (pattern.type === "ArrayPattern")
    pattern.elements.forEach((e) => bindPattern(ctx, e, taint));
  else if (pattern.type === "RestElement") bindPattern(ctx, pattern.argument, taint);
  else if (pattern.type === "AssignmentPattern") bindPattern(ctx, pattern.left, taint);
}
function jsCall(ctx, n) {
  const callee = n.callee;
  if (callee.type === "ArrowFunctionExpression" ||
      callee.type === "FunctionExpression") { // IIFE
    const keys = jsCallbackKeys(ctx, callee);
    const argTaints = n.arguments.map((a) => jsEval(ctx, a));
    const via = invokeJsCallbacks(ctx, n, keys, argTaints, n.arguments);
    if (via) return via;
    return union(...argTaints);
  }
  const argTaints = n.arguments.map((a) => jsEval(ctx, a));
  if (callee.type === "MemberExpression") {
    const prop = jsPropName(callee);
    const obj = callee.object;
    if (isConsoleObject(ctx, obj)) {
      argTaints.forEach((t) => sink(ctx, n, t, `console.${prop || "?"}()`));
      return new Set();
    }
    if (["call", "apply"].includes(prop) &&
        (isConsoleMember(ctx, obj) ||
         (obj.type === "Identifier" && ctx.consoleMethod.has(obj.name)))) {
      argTaints.slice(1).forEach((t) =>
        sink(ctx, n, t, `console method via .${prop}()`));
      return new Set();
    }
    if (prop === "assign" && obj.name === "Object") {
      const target = n.arguments[0];
      for (let i = 1; i < n.arguments.length; i++) {
        const srcNode = n.arguments[i];
        if (srcNode.type === "ObjectExpression")
          for (const pr of srcNode.properties)
            if (pr.type === "Property") {
              const k = String(pr.key.name || pr.key.value);
              if (["innerHTML", "outerHTML", "textContent", "innerText"].includes(k))
                sink(ctx, n, jsEval(ctx, pr.value),
                  `DOM insertion via Object.assign .${k}`);
              if (target.type === "Identifier")
                ctx.keyEnv.set(target.name + "\0" + k, jsEval(ctx, pr.value));
            }
      }
      if (target.type === "Identifier")
        ctx.env.set(target.name, union(jsVarTaint(ctx, target.name),
          ...argTaints.slice(1)));
      return argTaints[0] || new Set();
    }
    if (["push", "unshift", "splice", "add", "set"].includes(prop) &&
        obj.type === "Identifier") {
      ctx.env.set(obj.name, union(jsVarTaint(ctx, obj.name), ...argTaints));
      const cbs = jsCallbackKeys(ctx, n.arguments[0]);
      if (cbs.size && prop === "push") {
        globalKeyCb.set("\0push", union(globalKeyCb.get("\0push") || [], cbs));
      }
      return new Set();
    }
    if (prop && JS_DOM_SINKS.has(prop))
      argTaints.forEach((t) => sink(ctx, n, t, `DOM insertion via .${prop}()`));
    if (prop === "write" || prop === "writeln")
      argTaints.forEach((t) => sink(ctx, n, t, `DOM insertion via .${prop}()`));
    if (prop === "setAttribute" && argTaints[1])
      sink(ctx, n, argTaints[1], "DOM insertion via setAttribute");
    if (["assign", "replace"].includes(prop) &&
        (obj.name === "location" ||
         (obj.type === "MemberExpression" &&
          (obj.computed ? constStringJs(obj.property) : obj.property.name) === "location")))
      argTaints.forEach((t) => sink(ctx, n, t, `navigation via location.${prop}`));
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
      const keys = jsCallbackKeys(ctx, n.arguments[0]);
      const elem = jsEval(ctx, obj);
      const via = invokeJsCallbacks(ctx, n, keys, [elem], []);
      if (via) return via;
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
    const cbKeys = jsCallbackKeys(ctx, callee);
    const viaCb = invokeJsCallbacks(ctx, n, cbKeys, argTaints, n.arguments);
    if (viaCb) return viaCb;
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
      invokeJsCallbacks(ctx, n, jsCallbackKeys(ctx, n.arguments[0]),
        [new Set()], []);
      return new Set();
    }
    if (["parseFloat", "Number"].includes(callee.name) && argTaints[0]?.has("src"))
      report(ctx.file, line(n), "float-money",
        `${callee.name} on a sensitive money value; use integer cents`);
    const via = invokeJsCallbacks(ctx, n, jsCallbackKeys(ctx, callee),
      argTaints, n.arguments);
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
        const cbs = d.init ? jsCallbackKeys(ctx, d.init) : new Set();
        for (const k of ctx.lastCallCb || []) cbs.add(k);
        ctx.lastClosure = null; ctx.lastCallCb = new Set();
        if (d.id.type === "Identifier") {
          ctx.env.set(d.id.name, t);
          noteConsoleBinding(ctx, d.id.name, d.init);
          if (cbs.size) ctx.cbEnv.set(d.id.name, cbs);
          recordJsContainer(ctx, d.id.name, d.init);
          if (d.init?.type === "Literal" && typeof d.init.value === "number") {
            ctx.numEnv.set(d.id.name, new Set([d.init.value]));
            moneyLiteralPairCheck(ctx, d);
          }
          moneyAssignCheck(ctx, d.id.name, d.init, t);
        } else {
          if (isConsoleObject(ctx, d.init) && d.id.type === "ObjectPattern")
            for (const prop of d.id.properties)
              if (prop.value.type === "Identifier")
                ctx.consoleMethod.add(prop.value.name);
          bindPattern(ctx, d.id, t, d.init);
        }
      }
      return;
    case "ReturnStatement":
      if (n.argument) {
        for (const t of jsEval(ctx, n.argument)) ctx.returns.add(t);
        for (const k of jsCallbackKeys(ctx, n.argument)) ctx.returnCb.add(k);
        for (const k of ctx.lastCallCb || []) ctx.returnCb.add(k);
        ctx.lastCallCb = new Set();
      }
      return;
    case "SwitchStatement": {
      jsEval(ctx, n.discriminant);
      const pre = snapshot(ctx);
      let joined = pre;
      for (const c of n.cases) {
        restore(ctx, snapshot({ ...ctx, ...pre }));
        if (c.test) jsEval(ctx, c.test);
        c.consequent.forEach((stmt) => jsStmt(ctx, stmt));
        const caseSnap = snapshot(ctx);
        restore(ctx, snapshot({ ...ctx, ...joined }));
        mergeInto(ctx, joined, caseSnap);
        joined = snapshot(ctx);
      }
      restore(ctx, snapshot({ ...ctx, ...joined }));
      return;
    }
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
        const imported = s.type === "ImportDefaultSpecifier" ? "default"
          : s.imported?.name || s.local.name;
        if (exportedEnv.has(imported)) ctx.env.set(s.local.name, exportedEnv.get(imported));
        const cbs = union(exportedCb.get(imported) || []);
        if (functions.has("js:" + imported)) cbs.add("js:" + imported);
        if (cbs.size) ctx.cbEnv.set(s.local.name, cbs);
      }
      return;
    case "ExportNamedDeclaration": case "ExportDefaultDeclaration": {
      if (n.declaration) {
        if (["ArrowFunctionExpression", "FunctionExpression",
             "Identifier"].includes(n.declaration.type)) {
          const cbs = jsCallbackKeys(ctx, n.declaration);
          if (cbs.size) exportedCb.set("default", union(
            exportedCb.get("default") || [], cbs));
          exportedEnv.set("default", jsEval(ctx, n.declaration));
        } else {
          jsStmt(ctx, n.declaration);
          if (n.declaration.type === "VariableDeclaration")
            for (const d of n.declaration.declarations)
              if (d.id.type === "Identifier") {
                exportedEnv.set(d.id.name, ctx.env.get(d.id.name) || new Set());
                const cbs = ctx.cbEnv.get(d.id.name);
                if (cbs) exportedCb.set(d.id.name, union(
                  exportedCb.get(d.id.name) || [], cbs));
              }
          if (n.declaration.id) {
            const nm = n.type === "ExportDefaultDeclaration"
              ? "default" : n.declaration.id.name;
            exportedEnv.set(nm, new Set());
            if (functions.has("js:" + n.declaration.id.name))
              exportedCb.set(nm, union(exportedCb.get(nm) || [],
                ["js:" + n.declaration.id.name]));
          }
        }
      }
      for (const s of n.specifiers || []) {
        exportedEnv.set(s.exported.name, jsVarTaint(ctx, s.local.name));
        const cbs = jsCallbackKeys(ctx, s.local);
        if (cbs.size) exportedCb.set(s.exported.name, union(
          exportedCb.get(s.exported.name) || [], cbs));
      }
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
  const cost = entries.suppliercost ?? entries.suppliercostcents ??
    entries.costprice ?? entries.wholesale ?? entries.wholesalecents ??
    entries.wholesaleprice ?? entries.purchasecost ?? entries.unitcost ??
    entries.vendorcost ?? entries.vendorprice ?? entries.costcents ??
    entries.providerprice ?? entries.cost;
  const sell = entries.retailprice ?? entries.retailpricecents ??
    entries.sellprice ?? entries.sellpricecents ?? entries.price ??
    entries.pricecents ?? entries.retailcents ?? entries.sellcents ??
    entries.retail;
  if (cost !== undefined && sell !== undefined && sell < cost)
    report(ctx.file, line(n), "sell-below-buy",
      `literal sell price ${sell} is below literal supplier cost ${cost}`);
}
function moneyLiteralPairCheck(ctx, node) {
  const pick = (names) => {
    for (const nm of names) {
      for (const [k, v] of ctx.numEnv)
        if (norm(k) === nm) return [...v];
    }
    return null;
  };
  const cost = pick(["suppliercost", "suppliercostcents", "wholesale",
    "wholesalecents", "costprice", "purchasecost", "vendorcost"]);
  const sell = pick(["retailprice", "retailpricecents", "sellprice",
    "sellpricecents"]);
  if (cost && sell && Math.min(...sell) < Math.max(...cost))
    report(ctx.file, line(node), "sell-below-buy",
      `literal sell price ${Math.min(...sell)} is below literal supplier cost ${Math.max(...cost)}`);
}
// Idempotency: an executed balance/amount UPDATE needs a dominating
// executed claim: an idempotency insert/check or claim call that
// runs before the update and is not nested deeper than it (a claim
// in a dead or merely conditional branch, or a string literal that
// is never executed, does not waive). Every function is judged,
// changed list or not; a full local scan judges the whole tree.
function sqlStringPhp(n, vars) {
  if (!n) return null;
  const direct = constStringPhp(n);
  if (direct !== null) return direct;
  if (n.kind === "variable" && typeof n.name === "string")
    return vars.get(n.name) || null;
  if (n.kind === "encapsed")
    return n.value.map((part) =>
      part.expression?.kind === "string" ? part.expression.value : " ? ")
      .join("");
  if (n.kind === "bin" && n.type === ".") {
    const a = sqlStringPhp(n.left, vars), b = sqlStringPhp(n.right, vars);
    return a !== null || b !== null ? (a || " ? ") + (b || " ? ") : null;
  }
  if (n.kind === "call") { // $wpdb->prepare(fmt, ...) / sprintf(fmt, ...)
    const fmt = sqlStringPhp(n.arguments?.[0], vars);
    if (fmt !== null) return fmt;
  }
  return null;
}
function moneyEventsPhp(fn) {
  const events = [];
  const vars = new Map();
  let seq = 0;
  const visitExpr = (n, depth, dead) => {
    if (!n || typeof n !== "object") return;
    if (n.kind === "assign" && n.left?.kind === "variable" &&
        typeof n.left.name === "string") {
      const sql = sqlStringPhp(n.right, vars);
      if (sql !== null) vars.set(n.left.name, sql);
    }
    if (n.kind === "call") {
      const method = (n.what?.offset?.name || "").toLowerCase();
      const fname = (n.what?.name || "").toLowerCase().split("\\").pop();
      const executing = ["query", "exec", "execute", "prepare", "get_row",
        "get_var", "get_results", "get_col"].includes(method) ||
        ["mysqli_query", "pg_query", "mysql_query"].includes(fname);
      const sqlArg = fname.startsWith("mysqli") || fname.startsWith("pg_")
        ? n.arguments?.[1] : n.arguments?.[0];
      const sql = executing ? sqlStringPhp(sqlArg, vars) : null;
      if (sql !== null && method !== "prepare")
        events.push({ sql, depth, dead, seq: seq++ });
      const claimCall = /(claim|reserve)[a-z_]*idempot|idempot[a-z_]*(claim|reserve)/.test(fname) ||
        /(claim|reserve)[a-z_]*idempot|idempot[a-z_]*(claim|reserve)/.test(method);
      if (claimCall) events.push({ sql: "INSERT idempotency claim",
        depth, dead, seq: seq++ });
    }
    for (const v of Object.values(n)) {
      const skip = (c) => ["if", "while", "do", "for", "foreach",
        "switch", "case", "block", "try", "function", "class",
        "method", "closure", "arrowfunc"].includes(c.kind);
      if (Array.isArray(v)) v.forEach((c) => {
        if (c?.kind && !skip(c)) visitExpr(c, depth, dead);
      });
      else if (v && typeof v === "object" && v.kind && !skip(v)) {
        const childDead = dead ||
          (n.kind === "bin" && ["&&", "and"].includes(n.type) &&
           v === n.right && n.left?.kind === "boolean" && !n.left.value);
        visitExpr(v, depth, childDead);
      }
    }
  };
  const visitStmt = (n, depth, dead) => {
    if (Array.isArray(n)) { n.forEach((c) => visitStmt(c, depth, dead)); return; }
    if (!n || typeof n !== "object" || !n.kind) return;
    if (["function", "class", "method", "closure", "arrowfunc"].includes(n.kind))
      return;
    if (n.kind === "block" || n.kind === "program") {
      (n.children || []).forEach((c) => visitStmt(c, depth, dead));
      return;
    }
    if (n.kind === "if") {
      visitExpr(n.test, depth, dead);
      const testDead = n.test?.kind === "boolean" && !n.test.value;
      const elseDead = n.test?.kind === "boolean" && !!n.test.value;
      visitStmt(n.body, depth + 1, dead || testDead);
      if (n.alternate) visitStmt(n.alternate, depth + 1, dead || elseDead);
      return;
    }
    if (["while", "do", "for", "foreach"].includes(n.kind)) {
      const loopDead = n.test?.kind === "boolean" && !n.test.value;
      if (n.test) visitExpr(n.test, depth, dead);
      if (n.source) visitExpr(n.source, depth, dead);
      visitStmt(n.body, depth + 1, dead || loopDead);
      return;
    }
    if (n.kind === "switch") {
      visitExpr(n.test, depth, dead);
      for (const c of n.body?.children || [])
        visitStmt(c.body, depth + 1, dead);
      return;
    }
    if (n.kind === "try") {
      visitStmt(n.body, depth, dead);
      for (const c of n.catches || []) visitStmt(c.body, depth + 1, dead);
      if (n.always) visitStmt(n.always, depth, dead);
      return;
    }
    visitExpr(n, depth, dead);
  };
  visitStmt(fn.body, 0, false);
  return events;
}
function moneyEventsJs(fn) {
  const events = [];
  let seq = 0;
  const visit = (n, depth, dead) => {
    if (!n || typeof n.type !== "string") return;
    if (["FunctionDeclaration", "FunctionExpression",
         "ArrowFunctionExpression"].includes(n.type) && n !== fn.node) return;
    if (n.type === "IfStatement") {
      visit(n.test, depth, dead);
      const testDead = n.test?.type === "Literal" && !n.test.value;
      visit(n.consequent, depth + 1, dead || testDead);
      if (n.alternate) visit(n.alternate, depth + 1, dead);
      return;
    }
    if (n.type === "CallExpression") {
      const prop = n.callee?.type === "MemberExpression"
        ? (n.callee.computed ? constStringJs(n.callee.property)
                             : n.callee.property.name) : null;
      if (["query", "exec", "execute"].includes(prop)) {
        const sql = constStringJs(n.arguments[0]);
        if (sql !== null) events.push({ sql, depth, dead, seq: seq++ });
      }
      const fname = n.callee?.name || prop || "";
      if (/(claim|reserve)[A-Za-z_]*[Ii]dempot|[Ii]dempot[A-Za-z_]*(claim|reserve)/.test(fname))
        events.push({ sql: "INSERT idempotency claim", depth, dead, seq: seq++ });
    }
    for (const v of Object.values(n)) {
      if (Array.isArray(v)) v.forEach((c) => { if (c?.type) visit(c, depth, dead); });
      else if (v && typeof v === "object" && v.type) visit(v, depth, dead);
    }
  };
  visit(fn.body, 0, false);
  return events;
}
function moneyFunctionCheck(key, fn) {
  // With a changed list, judge functions in changed files; a
  // local full scan with no changed list judges every function.
  if (changed && !changed.has(fn.file.replace(/^\.\//, "")) &&
      !changed.has(fn.file)) return;
  const events = fn.lang === "php" ? moneyEventsPhp(fn) : moneyEventsJs(fn);
  const isUpdate = (sql) => /^\s*update\b/i.test(sql) &&
    /(balance|amount_cents|wallet|ledger)/i.test(sql);
  const isClaim = (sql) =>
    (/\binsert\b/i.test(sql) && /idempot/i.test(sql)) ||
    (/\bselect\b/i.test(sql) && /idempot/i.test(sql));
  for (const ev of events) {
    if (!isUpdate(ev.sql) || ev.dead) continue;
    const claimed = events.some((c) => isClaim(c.sql) && !c.dead &&
      c.seq < ev.seq && c.depth <= ev.depth);
    if (!claimed)
      report(fn.file, line(fn.node), "non-idempotent-money",
        `${key.split(/[:]/).pop()}() executes a balance/amount UPDATE with no dominating executed idempotency claim before it`);
  }
}

// ---------- summaries to actual convergence ----------
function analyseFunction(key, fn, summary) {
  const ctx = newCtx(fn.file, fn.lang);
  ctx.summary = summary;
  ctx.paramNames = fn.params;
  if (fn.captures) for (const [k, v] of fn.captures) ctx.env.set(k, v);
  fn.params.forEach((p, i) => {
    if (p) {
      const label = "p@" + key + "@" + i;
      ctx.ownLabels.set(label, i);
      ctx.env.set(p, isSensitiveName(p) ? SRC : new Set([label]));
    }
  });
  if (fn.lang === "php") phpStmt(ctx, fn.body);
  else if (fn.body) jsStmt(ctx, fn.body);
  summary.returns = union(summary.returns, ctx.returns);
  for (const k of ctx.returnCb) summary.returnCb.add(k);
}
const summaryState = () => JSON.stringify([...summaries.entries()].sort()
  .map(([k, s]) => [k, [...s.returns].sort(), [...s.sinkParams].sort(),
    [...s.sinkLabels].sort(), [...s.returnCb].sort(),
    s.sinkSource, [...s.outParams.entries()].map(([i, t]) => [i, [...t].sort()])]));
function runFixpoint() {
  for (let pass = 0; pass < 60; pass++) {
    const before = summaryState();
    for (const [key, fns] of [...functions.entries()])
      for (const fn of fns) analyseFunction(key, fn, summaries.get(key));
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
         /\.(php|php5|inc|phtml|js|mjs|cjs|jsx|ts|tsx|sql|json|ya?ml|xml|sh|py)$/i.test(f)) ||
        [".htaccess", ".npmrc"].includes(base.toLowerCase()))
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
