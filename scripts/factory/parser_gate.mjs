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
//          [--skip-money-path] [--changed a.php,b.js |
//          --changed-file list.z] [paths...]
// --skip-money-path / --merged-main are for push-to-main CI
// only: the merged head already passed the policy checks on its
// pull request (the policy-approved label exists only on the PR
// event), so the policy-dependent rules (money-path, and for
// --merged-main also unscanned-executable) are skipped; secrecy,
// parse and idempotency checks run in full.
// Paths default to the repository root (vendor/node_modules/.git
// excluded from scanning; a changed executable file there fails).
import { readFileSync, readdirSync, statSync, existsSync } from "node:fs";
import { join, extname } from "node:path";
import * as acorn from "acorn";
import jsx from "acorn-jsx";
import PhpParser from "php-parser";

const args = process.argv.slice(2);
const policyApproved = args.includes("--policy-approved");
const skipMoneyPath = args.includes("--skip-money-path") ||
  args.includes("--merged-main");
const mergedMain = args.includes("--merged-main");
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
  } else if (args[i] !== "--policy-approved" &&
             args[i] !== "--skip-money-path" &&
             args[i] !== "--merged-main") roots.push(args[i]);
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
// Supplier-cost-derived values carry a second label so markup
// declassification can tell cost*2 (retail) from api_key*2 (leak).
const isCostName = (s) => {
  if (!s) return false;
  const n = norm(s);
  return ["suppliercost", "costprice", "wholesale", "buyprice",
    "purchaseprice", "purchasecost", "unitcost", "vendorcost",
    "costcents", "providerprice", "vendorprice", "supplierprice"]
    .some((k) => n.includes(k)) || n === "cost" || n.endsWith("cost") ||
    n.endsWith("costcents");
};
const taintForName = (s) => !isSensitiveName(s) ? new Set()
  : isCostName(s) ? new Set(["src", "cost"]) : SRC;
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
const PHP_EXT = [".php", ".php4", ".php5", ".php7", ".php8", ".phps",
  ".inc", ".phtml", ".pht"];
const JS_EXT = [".js", ".mjs", ".cjs", ".jsx"];
function collect(path, out, isRoot = false) {
  let st;
  try { st = statSync(path); } catch {
    if (isRoot)
      report(path, 1, "scan-root-missing",
        "scan root does not exist; failing closed, never PASS");
    return;
  }
  if (st.isDirectory()) {
    for (const e of readdirSync(path).sort()) {
      if (["node_modules", "vendor", ".git"].includes(e)) continue;
      collect(join(path, e), out, false);
    }
  } else if ([...PHP_EXT, ...JS_EXT].includes(extname(path).toLowerCase())) out.push(path);
}
const files = [];
for (const r of roots) collect(r, files, true);
if (!files.length)
  report("(gate)", 1, "zero-file-scan",
    "scan found zero parseable PHP/JS files; failing closed, never PASS");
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
      parsed.push({ file, lang: "js", ast: acorn.Parser.extend(jsx()).parse(code,
        { ecmaVersion: "latest", sourceType: "module", locations: true }) });
  } catch (e) {
    report(file, e.lineNumber || e.loc?.line, "parse-failure",
      `file does not parse, gate fails closed: ${String(e.message).split("\n")[0]}`);
  }
}
// Changed files default-deny: anything this gate cannot parse
// fails closed unless it is a known safe doc/asset or the change
// is policy-approved (reviewer + security inspected it). Parsed
// PHP/JS files that were not scanned (vendor/node_modules or
// outside the roots) also fail.
const SAFE_CHANGED_EXT = new Set([".md", ".markdown", ".rst", ".txt",
  ".png", ".jpg", ".jpeg", ".gif", ".webp", ".avif", ".ico", ".bmp",
  ".pdf", ".csv", ".css", ".woff", ".woff2", ".ttf", ".otf", ".eot",
  ".mp3", ".mp4", ".webm", ".mov"]);
const SAFE_CHANGED_BASE = new Set(["license", "licence", "readme",
  "notice", "authors", "changelog", "copying"]);
if (changed) {
  const scanned = new Set(files.map((f) => f.replace(/^\.\//, "")));
  for (const f of changed) {
    if (!existsSync(f)) continue; // deleted file: nothing to scan
    const ext = extname(f.replace(/["']+$/, "")).toLowerCase();
    const base = f.split("/").pop().toLowerCase();
    if ([...PHP_EXT, ...JS_EXT].includes(ext)) {
      if (!scanned.has(f.replace(/^\.\//, "")))
        report(f, 1, "unscanned-executable",
          "changed executable file was not scanned (vendor/node_modules or outside scan roots)");
      continue;
    }
    let safe = SAFE_CHANGED_EXT.has(ext) && base !== "requirements.txt";
    if (!ext) {
      // No-extension files are safe only as named docs with no
      // executable bit and no shebang; Dockerfile/Makefile and
      // friends are executable/config and fail closed.
      let executable = false;
      try {
        executable = (statSync(f).mode & 0o111) !== 0 ||
          readFileSync(f, "utf8").startsWith("#!");
      } catch { executable = true; }
      safe = SAFE_CHANGED_BASE.has(base) && !executable;
    }
    if (!safe && !policyApproved && !mergedMain)
      report(f, 1, "unscanned-executable",
        "changed executable/config file this gate cannot parse (default-deny; only known safe docs/assets are allowlisted); needs policy-approved inspection");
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
      outParams: new Map(), returnCb: new Set(),
      returnKeyCb: new Map() });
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
const phpConstStrings = new Map(); // CONST name -> string value
const jsConstStrings = new Map(); // name -> Set of literal strings
const traitAdaptations = [];
for (const { file, lang, ast } of parsed) {
  if (lang === "php") {
    const visit = (n, ns) => {
      if (!n || typeof n !== "object" || !n.kind) return;
      if (n.kind === "namespace") {
        const inner = n.name ? n.name.toLowerCase() + "\\" : "";
        (n.children || []).forEach((c) => visit(c, inner));
        return;
      }
      if (n.kind === "const" || n.kind === "constantstatement")
        for (const item of n.items || n.constants || []) {
          const nm = item.name?.name || item.name;
          const val = item.value?.kind === "string" ? item.value.value : null;
          if (nm && val !== null) phpConstStrings.set(nm, val);
        }
      if (n.kind === "function" && n.name?.name) {
        const fn = { params: n.arguments.map((a) => a.name?.name),
          byref: n.arguments.map((a) => !!a.byref), body: n.body, file,
          lang, node: n, namespace: ns.replace(/\\$/, "") };
        registerFunction("php:" + ns + n.name.name.toLowerCase(), fn);
      }
      if ((n.kind === "class" || n.kind === "trait" || n.kind === "interface") &&
          Array.isArray(n.body)) {
        for (const m of n.body) {
          if (m.kind === "method" && m.name?.name) {
            const fn = { params: m.arguments.map((a) => a.name?.name),
              byref: m.arguments.map((a) => !!a.byref), body: m.body, file,
              lang, node: m, namespace: ns.replace(/\\$/, ""),
              className: n.name?.name ? n.name.name.toLowerCase() : null };
            if (n.name?.name)
              registerFunction(`php:${n.name.name.toLowerCase()}::${m.name.name.toLowerCase()}`, fn);
            registerFunction("phpmethod:" + m.name.name.toLowerCase(), fn);
          }
          if (m.kind === "traituse" && n.name?.name)
            for (const ad of m.adaptations || [])
              if (ad.kind === "traitalias" && ad.method && ad.as?.name)
                traitAdaptations.push({ cls: n.name.name.toLowerCase(),
                  method: String(ad.method).toLowerCase(),
                  alias: ad.as.name.toLowerCase(),
                  trait: (ad.trait?.name || m.traits?.[0]?.name || "")
                    .split("\\").pop().toLowerCase() });
        }
      }
      for (const v of Object.values(n)) {
        if (Array.isArray(v)) v.forEach((c) => visit(c, ns));
        else if (v && typeof v === "object" && v.kind) visit(v, ns);
      }
    };
    visit(ast, "");
  } else {
    walkJs(ast, (n) => {
      if (n.type === "VariableDeclarator" && n.id?.type === "Identifier" &&
          n.init) {
        const v = n.init.type === "Literal" &&
          typeof n.init.value === "string" ? n.init.value : null;
        if (v !== null)
          jsConstStrings.set(n.id.name,
            union(jsConstStrings.get(n.id.name) || [], [v]));
      }
      if (n.type === "FunctionDeclaration" && n.id)
        registerFunction("js:" + n.id.name,
          { params: n.params.map((p) => p.name), body: n.body, file, lang, node: n });
      if ((n.type === "ClassDeclaration" || n.type === "ClassExpression") &&
          n.id?.name)
        for (const m of n.body?.body || [])
          if (m.type === "MethodDefinition" && (m.key?.name || m.key?.value))
            registerFunction(`js:${n.id.name}::${m.key.name || m.key.value}`,
              { params: m.value.params.map((p) => p.name),
                body: m.value.body, file, lang, node: m.value,
                className: n.id.name });
      if (n.type === "MethodDefinition" && (n.key?.name || n.key?.value))
        registerFunction("jsmethod:" + (n.key.name || n.key.value),
          { params: n.value.params.map((p) => p.name), body: n.value.body, file, lang, node: n.value });
      if (n.type === "Property" && (n.value?.type === "FunctionExpression" ||
          n.value?.type === "ArrowFunctionExpression") &&
          (n.key?.name || n.key?.value))
        registerFunction("jsmethod:" + (n.key.name || n.key.value),
          { params: n.value.params.map((p) => p.name), body: n.value.body, file, lang, node: n.value });
    });
  }
}
// Trait method aliases: use T { run as run2; } makes run2 the same
// body as T::run; register it under the alias name too.
for (const { cls, method, alias, trait } of traitAdaptations) {
  const sources = [
    ...(trait ? functions.get(`php:${trait}::${method}`) || [] : []),
    ...(functions.get("phpmethod:" + method) || []),
  ];
  for (const fn of sources) {
    registerFunction(`php:${cls}::${alias}`, fn);
    registerFunction("phpmethod:" + alias, fn);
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
// A WordPress core function name counts only when it really is
// the global one: a locally or namespaced-defined wp_die() or
// current_user_can(), a qualified Evil\wp_die(), or a
// use-function alias to another namespace is impersonation and
// never excuses a sink or counts as an exit.
function isGlobalWpFunction(file, namespace, rawName, target) {
  const raw = String(rawName || "").toLowerCase();
  const globalDefined = (functions.get("php:" + target) || [])
    .some((f) => !f.namespace);
  if (globalDefined) return false;
  if (raw === "\\" + target) return true;
  if (raw.includes("\\")) return false;
  const alias = phpUseAlias.get(file)?.get(raw);
  if (alias) return alias === target;
  if (raw !== target) return false;
  const ns = String(namespace || "").toLowerCase();
  if (ns && (functions.get(`php:${ns}\\${target}`) || []).length)
    return false;
  return true;
}
// Resolve an unqualified PHP function call the way PHP does:
// use-function alias first, then a same-namespace definition,
// then the global function. Qualified names resolve exactly.
function resolvePhpFunctionKey(file, namespace, rawName) {
  const raw = String(rawName || "").toLowerCase().replace(/^\\/, "");
  if (!raw) return null;
  if (raw.includes("\\")) return "php:" + raw;
  const alias = phpUseAlias.get(file)?.get(raw);
  if (alias) return "php:" + alias;
  const ns = String(namespace || "").toLowerCase();
  if (ns && functions.has(`php:${ns}\\${raw}`))
    return `php:${ns}\\${raw}`;
  return "php:" + raw;
}
const asSet = (v) => v instanceof Set ? v : v ? new Set([v]) : new Set();
function sink(ctx, node, taint, what) {
  taint = new Set([...taint].filter((t) => t !== "cost"));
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
  } else if (taint.has("src") || [...taint].some((t) => t.startsWith("dyn@"))) {
    report(ctx.file, line(node), "secrecy-leak", `sensitive value reaches ${what}`);
  }
}
const ownLabelIndex = (key, t) => {
  const prefix = "p@" + key + "@";
  return t.startsWith(prefix) ? Number(t.slice(prefix.length)) : null;
};
function resolveLabels(key, labels, argTaints, argNodes, ctx) {
  let out = new Set();
  for (const t of labels) {
    if (t === "src") out = union(out, SRC);
    else if (t === "cost") out = union(out, ["cost"]);
    else if (t.startsWith("dyn@")) {
      // Dynamic getter key: the value is sensitive only if the
      // actual key argument is sensitive or still unknown.
      const i = ownLabelIndex(key, t.slice(4));
      const arg = i === null ? null : argNodes?.[i];
      const keys = arg && ctx ? resolveKeyStrings(ctx, arg) : null;
      if (keys === null) {
        // Key is a caller parameter: keep it dynamic one level up.
        const nm = arg?.kind === "variable" ? arg.name
          : arg?.type === "Identifier" ? arg.name : null;
        const pi = nm && ctx?.summary ? ctx.paramNames.indexOf(nm) : -1;
        out = pi >= 0 && ctx.fnKey
          ? union(out, ["dyn@p@" + ctx.fnKey + "@" + pi])
          : union(out, SRC);
      } else for (const k of keys) out = union(out, taintForName(k));
    } else {
      const i = ownLabelIndex(key, t);
      out = i === null ? union(out, [t]) : union(out, argTaints[i] || []);
    }
  }
  return out;
}
// Possible literal strings for a getter key expression, or null
// when the key is genuinely dynamic/unknown.
function resolveKeyStrings(ctx, n) {
  if (!n) return null;
  if (ctx.lang === "php") {
    const direct = constStringPhp(n);
    if (direct !== null) return new Set([direct]);
    if (n.kind === "variable" && typeof n.name === "string")
      return ctx.strEnv.get(n.name) || null;
    if ((n.kind === "constant" || n.kind === "name") &&
        phpConstStrings.has(n.name))
      return new Set([phpConstStrings.get(n.name)]);
    if (n.kind === "bin" && n.type === ".") {
      const a = resolveKeyStrings(ctx, n.left);
      const b = resolveKeyStrings(ctx, n.right);
      if (a && b) return new Set([...a].flatMap((x) =>
        [...b].map((y) => x + y)));
      return null;
    }
    if (n.kind === "retif") {
      const a = n.trueExpr ? resolveKeyStrings(ctx, n.trueExpr)
        : resolveKeyStrings(ctx, n.test);
      const b = resolveKeyStrings(ctx, n.falseExpr);
      return a && b ? union(a, b) : null;
    }
    if (n.kind === "bin" && n.type === "??") {
      const a = resolveKeyStrings(ctx, n.left);
      const b = resolveKeyStrings(ctx, n.right);
      return a && b ? union(a, b) : null;
    }
    return null;
  }
  const direct = constStringJs(n);
  if (direct !== null) return new Set([direct]);
  if (n.type === "Identifier")
    return ctx.strEnv.get(n.name) || jsConstStrings.get(n.name) || null;
  if (n.type === "BinaryExpression" && n.operator === "+") {
    const a = resolveKeyStrings(ctx, n.left);
    const b = resolveKeyStrings(ctx, n.right);
    if (a && b) return new Set([...a].flatMap((x) =>
      [...b].map((y) => x + y)));
    return null;
  }
  if (n.type === "ConditionalExpression" || n.type === "LogicalExpression") {
    const a = resolveKeyStrings(ctx, n.consequent || n.left);
    const b = resolveKeyStrings(ctx, n.alternate || n.right);
    return a && b ? union(a, b) : null;
  }
  return null;
}
// Taint for a dynamic-key getter: literal keys judged by name,
// a parameter key stays dynamic for the caller, anything else
// unknown fails closed as sensitive.
function dynamicGetterTaint(ctx, keyNode) {
  const keys = resolveKeyStrings(ctx, keyNode);
  if (keys !== null) {
    let out = new Set();
    for (const k of keys) out = union(out, taintForName(k));
    return out;
  }
  const nm = keyNode?.kind === "variable" ? keyNode.name
    : keyNode?.type === "Identifier" ? keyNode.name : null;
  const pi = nm && ctx.summary ? ctx.paramNames.indexOf(nm) : -1;
  if (pi >= 0 && ctx.fnKey)
    return new Set(["dyn@p@" + ctx.fnKey + "@" + pi]);
  return SRC;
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
    sink(ctx, node, resolveLabels(key, s.sinkLabels, argTaints, argNodes, ctx),
      `${what} (captured value is sunk inside the callee)`);
  // Out-parameters: callee assigns taint into a by-ref parameter.
  if (argNodes) for (const [i, t] of s.outParams) {
    const a = argNodes[i];
    const name = a?.kind === "variable" ? a.name : a?.type === "Identifier" ? a.name : null;
    if (name && typeof name === "string") {
      const mapped = resolveLabels(key, t, argTaints, argNodes, ctx);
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
    const resolved = resolveLabels(key, cs.sinkLabels, argTaints, argNodes, ctx);
    if (resolved.has("src")) {
      cs.sinkSource = true;
      cs.sinkAt = cs.sinkAt || { file: ctx.file, line: line(node), what };
    }
    for (const t of resolved) if (t !== "src") cs.sinkLabels.add(t);
    for (const fn of functions.get(cbKey) || [])
      if (fn.captures) for (const [k, v] of fn.captures)
        fn.captures.set(k, union(v, resolveLabels(key, v, argTaints, argNodes, ctx)));
  }
  ctx.lastReturnKeyCb = new Map();
  for (const [k, v] of s.returnKeyCb || [])
    ctx.lastReturnKeyCb.set(k, new Set(v));
  return resolveLabels(key, s.returns, argTaints, argNodes, ctx);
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
  "superAlias", "numEnv", "strEnv", "arrayKeyStrs",
  "affineEnv", "keyAffineEnv", "containerCanon"];
const CTX_SETS = ["consoleAlias", "consoleMethod", "docAlias", "windowAlias",
  "namespaceImports"];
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
  for (const k of CTX_MAPS) {
    if (k === "containerCanon") {
      const out = new Map();
      for (const key of new Set([...a[k].keys(), ...b[k].keys()]))
        out.set(key, a[k].get(key) === b[k].get(key)
          ? a[k].get(key) : key + "\0unknown");
      snap[k] = out;
    } else if (k === "affineEnv" || k === "keyAffineEnv") {
      // A cost-derived form survives a join only if both
      // paths agree exactly; otherwise it is unknown-derived
      // (null) and can never declassify as a markup.
      const out = new Map();
      for (const key of new Set([...a[k].keys(), ...b[k].keys()])) {
        const x = a[k].get(key), y = b[k].get(key);
        out.set(key, x && y && affineEqual(x, y) ? x : null);
      }
      snap[k] = out;
    } else snap[k] = mergeMap(a[k], b[k]);
  }
  for (const k of CTX_SETS) snap[k] = new Set([...a[k], ...b[k]]);
  restore(ctx, snap);
}
function newCtx(file, lang) {
  return { file, lang, env: new Map(), keyEnv: new Map(), cbEnv: new Map(),
    keyCb: new Map(), classEnv: new Map(), numEnv: new Map(),
    superAlias: new Map(), strEnv: new Map(), arrayKeyStrs: new Map(),
    affineEnv: new Map(), keyAffineEnv: new Map(),
    containerCanon: new Map(),
    namespaceImports: new Set(),
    consoleAlias: new Set(["console"]),
    consoleMethod: new Set(), docAlias: new Set(["document"]),
    windowAlias: new Set(["window", "globalThis", "self"]),
    guarded: false, summary: null, ownLabels: new Map(),
    returns: new Set(), returnCb: new Set(), returnKeyCb: new Map(),
    topLevel: false, fnKey: null, namespace: "", className: null,
    lastClosure: null, lastCallCb: new Set(), lastReturnKeyCb: new Map(),
    globalVars: new Set(), extracted: null, paramNames: [],
    loopDepth: 0, switchDepth: 0, hasGoto: false };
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
  if (isSensitiveName(name)) return taintForName(name);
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
  if (n.kind === "retif") // ternary callback identity unions both
    return union(phpCallbackKeys(ctx, n.trueExpr || n.test),
      phpCallbackKeys(ctx, n.falseExpr));
  if (n.kind === "match")
    return union(...(n.arms || []).map((a) => phpCallbackKeys(ctx, a.body)));
  if (n.kind === "bin" && ["??", "||", "&&", "or", "and"].includes(n.type))
    return union(phpCallbackKeys(ctx, n.left), phpCallbackKeys(ctx, n.right));
  if (n.kind === "assign") return phpCallbackKeys(ctx, n.right);
  if (n.kind === "variable" && typeof n.name === "string")
    return union(ctx.cbEnv.get(n.name) || [], globalCb.get(n.name) || []);
  if (n.kind === "array") {
    const items = n.items.filter(Boolean);
    if (items.length === 2) {
      // [$o, $c ? 'run' : 'safe'] / [$c ? $o : $p, 'run']
      const methods = new Set();
      const collectMethods = (x) => {
        const m = constStringPhp(x);
        if (m) methods.add(m.toLowerCase());
        else if (x?.kind === "retif") {
          collectMethods(x.trueExpr || x.test); collectMethods(x.falseExpr);
        } else if (x?.kind === "match")
          (x.arms || []).forEach((a) => collectMethods(a.body));
      };
      collectMethods(items[1].value);
      const out = new Set();
      for (const m of methods) {
        if (PHP_SINK_FUNCS.has(m)) out.add("sink:" + m);
        out.add("phpmethod:" + m);
      }
      if (out.size) return out;
    }
  }
  if (n.kind === "call" && (n.arguments || []).some(
      (a) => a.kind === "variadicplaceholder")) {
    // First-class callable: error_log(...), $o->run(...), C::run(...)
    const what = n.what;
    if (what.kind === "propertylookup" || what.kind === "nullsafepropertylookup" ||
        what.kind === "staticlookup") {
      const method = (what.offset?.name || constStringPhp(what.offset) || "")
        .toLowerCase();
      if (!method) return new Set();
      if (PSR3.includes(method)) return new Set(["sink:" + method]);
      const out = new Set(["phpmethod:" + method]);
      if (what.kind === "staticlookup" && what.what?.name)
        out.add(`php:${what.what.name.toLowerCase()}::${method}`);
      if (what.what?.kind === "variable" && typeof what.what.name === "string")
        for (const cls of union(ctx.classEnv.get(what.what.name) || [],
            varClass.get(what.what.name) || []))
          if (cls) out.add(`php:${cls}::${method}`);
      return out;
    }
    const name = (what.name || "").toLowerCase().replace(/^\\/, "");
    const short = name.split("\\").pop();
    if (PHP_SINK_FUNCS.has(short)) return new Set(["sink:" + short]);
    const alias = phpUseAlias.get(ctx.file)?.get(short);
    return new Set(["php:" + (alias || name)]);
  }
  if (n.kind === "call") {
    // Returned container: make()['f'] is handled by the caller via
    // lastReturnKeyCb; a direct returned callback unions here.
    phpEval(ctx, n);
    const out = union(ctx.lastCallCb || []);
    ctx.lastCallCb = new Set();
    return out;
  }
  if (n.kind === "offsetlookup" || n.kind === "propertylookup" ||
      n.kind === "nullsafepropertylookup") {
    const key = n.offset?.kind === "string" ? n.offset.value
      : n.offset?.kind === "number" ? String(n.offset.value)
      : n.offset?.name || null;
    const base = n.what?.kind === "variable" ? n.what.name : null;
    let out = new Set();
    if (base && key !== null)
      out = union(out, ctx.keyCb.get(base + "\0" + key) || [],
        globalKeyCb.get(base + "\0" + key) || []);
    if (base) // pushed / dynamic-key entries live under "*"
      out = union(out, ctx.keyCb.get(base + "\0*") || [],
        globalKeyCb.get(base + "\0*") || []);
    if (key) out = union(out, globalKeyCb.get("\0" + key) || []);
    if (n.what?.kind === "call") {
      // make()['f'](...) / make()[0](...)
      phpEval(ctx, n.what);
      if (key !== null)
        out = union(out, ctx.lastReturnKeyCb.get(key) || []);
      out = union(out, ctx.lastReturnKeyCb.get("*") || []);
      ctx.lastReturnKeyCb = new Map();
    }
    return out;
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
      if (key && isSensitiveName(key)) return taintForName(key);
      return union(phpEval(ctx, what), n.offset ? phpEval(ctx, n.offset) : []);
    }
    case "propertylookup": case "nullsafepropertylookup": {
      const name = n.offset?.name || constStringPhp(n.offset);
      if (name && isSensitiveName(name)) return taintForName(name);
      if (name && propEnv.has(name)) return union(propEnv.get(name), phpEval(ctx, n.what));
      const base = phpEval(ctx, n.what);
      // Magic __get: an unknown property read runs __get($name).
      const classes = n.what?.kind === "variable"
        ? union(ctx.classEnv.get(n.what.name) || [],
            varClass.get(n.what.name) || []) : new Set();
      let viaGet = null;
      for (const cls of classes)
        if (cls && functions.has(`php:${cls}::__get`))
          viaGet = union(viaGet || [], callSummary(ctx, n,
            `php:${cls}::__get`, [new Set()], "__get()", []) || []);
      if (!viaGet && !classes.size && functions.has("phpmethod:__get"))
        viaGet = callSummary(ctx, n, "phpmethod:__get", [new Set()],
          "__get()", []);
      return union(base, viaGet || []);
    }
    case "staticlookup": {
      const name = n.offset?.name;
      const cls = n.what?.name?.toLowerCase();
      if (name && isSensitiveName(name)) return taintForName(name);
      if (cls && name && staticEnv.has(cls + "::" + name))
        return staticEnv.get(cls + "::" + name);
      return new Set();
    }
    case "constant": case "name":
      return isSensitiveName(n.name) ? taintForName(n.name) : new Set();
    case "string": case "number": case "boolean": case "nullkeyword":
      return new Set();
    case "encapsed":
      return union(...n.value.map((p) => phpEval(ctx, p.expression)));
    case "bin": {
      if (["&&", "||", "and", "or"].includes(n.type)) {
        // Short-circuit: right side may not run, join unions both.
        // current_user_can('manage_options') && error_log($secret)
        // only runs the sink for admins, so it is guarded; the
        // negated form with || is the same guard.
        phpEval(ctx, n.left);
        const pol = capPolarity(ctx, n.left);
        const rightGuarded = ctx.guarded ||
          (["&&", "and"].includes(n.type) && pol === "pos") ||
          (["||", "or"].includes(n.type) && pol === "neg");
        const pre = snapshot(ctx);
        phpEval({ ...ctx, guarded: rightGuarded }, n.right);
        mergeInto(ctx, pre, snapshot(ctx));
        return new Set();
      }
      if (n.type === "??") {
        const l = phpEval(ctx, n.left);
        const pre = snapshot(ctx);
        const r = phpEval(ctx, n.right);
        mergeInto(ctx, pre, snapshot(ctx));
        return union(l, r);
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
      const pol = capPolarity(ctx, n.test);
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
    case "match": {
      phpEval(ctx, n.cond);
      const pre = snapshot(ctx);
      let joined = pre, t = new Set();
      for (const arm of n.arms || []) {
        restore(ctx, snapshot({ ...ctx, ...pre }));
        (arm.conds || []).forEach((c) => phpEval(ctx, c));
        t = union(t, phpEval(ctx, arm.body));
        const armSnap = snapshot(ctx);
        restore(ctx, snapshot({ ...ctx, ...joined }));
        mergeInto(ctx, joined, armSnap);
        joined = snapshot(ctx);
      }
      restore(ctx, snapshot({ ...ctx, ...joined }));
      return t;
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
        namespace: ctx.namespace || "", className: ctx.className || null,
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
    if (/(sell|retail|price)/i.test(left.name) &&
        isProvableMarkup(ctx, n.right, right))
      t = new Set();
    setVar(left.name, t);
    if (n.operator === ".=") {
      const prev = ctx.strEnv.get(left.name);
      const add = resolveKeyStrings(ctx, n.right);
      if (prev && add)
        ctx.strEnv.set(left.name, new Set([...prev].flatMap((x) =>
          [...add].map((y) => x + y))));
      else ctx.strEnv.delete(left.name);
      const joined = ctx.strEnv.get(left.name);
      if (joined) {
        const joinedCbs = new Set();
        for (const str of joined) {
          const one = resolvePhpCallback(ctx,
            { kind: "string", value: str });
          if (one) joinedCbs.add(one);
        }
        if (joinedCbs.size) ctx.cbEnv.set(left.name, joinedCbs);
      }
    }
    if (n.operator === "=" || n.operator === "??=") {
      const strs = resolveKeyStrings(ctx, n.right);
      if (strs) ctx.strEnv.set(left.name, strs);
      else ctx.strEnv.delete(left.name);
      // Returned container callbacks: $a = make(); $a['f'](...)
      for (const [k, v] of ctx.lastReturnKeyCb || []) {
        ctx.keyCb.set(left.name + "\0" + k,
          union(ctx.keyCb.get(left.name + "\0" + k) || [], v));
        globalKeyCb.set(left.name + "\0" + k,
          union(globalKeyCb.get(left.name + "\0" + k) || [], v));
        globalKeyCb.set("\0" + k,
          union(globalKeyCb.get("\0" + k) || [], v));
      }
      ctx.lastReturnKeyCb = new Map();
      // $a = match(...) { ... [fn] } / $a = $c ? [fn] : []
      const recordContainer = (expr) => {
        if (!expr) return;
        if (expr.kind === "array")
          expr.items.filter(Boolean).forEach((item, i) => {
            const k = item.key?.kind === "string" ? item.key.value
              : item.key?.kind === "number" ? String(item.key.value)
              : String(i);
            const itemCbs = phpCallbackKeys(ctx, item.value);
            if (itemCbs.size) {
              ctx.keyCb.set(left.name + "\0" + k,
                union(ctx.keyCb.get(left.name + "\0" + k) || [], itemCbs));
              globalKeyCb.set(left.name + "\0" + k,
                union(globalKeyCb.get(left.name + "\0" + k) || [], itemCbs));
              globalKeyCb.set("\0" + k,
                union(globalKeyCb.get("\0" + k) || [], itemCbs));
            }
          });
        else if (expr.kind === "match")
          (expr.arms || []).forEach((a) => recordContainer(a.body));
        else if (expr.kind === "retif") {
          recordContainer(expr.trueExpr || expr.test);
          recordContainer(expr.falseExpr);
        } else if (expr.kind === "bin" && expr.type === "??") {
          recordContainer(expr.left); recordContainer(expr.right);
        }
      };
      recordContainer(n.right);
    }
    if (n.right.kind === "variable" && SUPERGLOBALS.includes(n.right.name)) {
      ctx.superAlias.set(left.name, n.right.name);
      if (ctx.topLevel) globalSuper.set(left.name, n.right.name);
    } else if (n.operator === "=") ctx.superAlias.delete(left.name);
    if (n.operator === "=" || n.operator === "??=") {
      if (cbs.size) {
        ctx.cbEnv.set(left.name, n.operator === "??="
          ? union(ctx.cbEnv.get(left.name) || [], cbs) : cbs);
        if (ctx.topLevel) globalCb.set(left.name, union(globalCb.get(left.name) || [], cbs));
      } else if (n.operator === "=") ctx.cbEnv.delete(left.name);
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
    if (n.right.kind === "array") {
      const keyStrs = new Set();
      n.right.items.filter(Boolean).forEach((item) => {
        if (item.key?.kind === "string") keyStrs.add(item.key.value);
      });
      if (keyStrs.size) ctx.arrayKeyStrs.set(left.name, keyStrs);
      n.right.items.filter(Boolean).forEach((item, i) => {
        const k = item.key?.kind === "string" ? item.key.value
          : item.key?.kind === "number" ? String(item.key.value) : String(i);
        const itemTaint = phpEval(ctx, item.value);
        ctx.keyEnv.set(left.name + "\0" + k,
          /(sell|retail|price)/i.test(k) &&
          isProvableMarkup(ctx, item.value, itemTaint)
            ? new Set() : itemTaint);
        recordKeyAffine(ctx, left.name, k, item.value, itemTaint);
        const itemCbs = phpCallbackKeys(ctx, item.value);
        if (itemCbs.size) {
          ctx.keyCb.set(left.name + "\0" + k, itemCbs);
          globalKeyCb.set(left.name + "\0" + k,
            union(globalKeyCb.get(left.name + "\0" + k) || [], itemCbs));
          globalKeyCb.set("\0" + k,
            union(globalKeyCb.get("\0" + k) || [], itemCbs));
        }
      });
    }
    recordAffine(ctx, left.name, n.right, right, n.operator);
    moneyAssignCheck(ctx, left.name, n.right, right);
  } else if (left.kind === "offsetlookup" || left.kind === "propertylookup" ||
             left.kind === "staticlookup") {
    const name = left.kind === "offsetlookup"
      ? (constStringPhp(left.offset) ||
         (left.offset?.kind === "number" ? String(left.offset.value) : null))
      : (left.offset?.name || constStringPhp(left.offset) ||
         (left.offset?.kind === "number" ? String(left.offset.value) : null));
    if (cbs.size) {
      // $a[] = fn / $a[$k] = fn: index unknown, wildcard entry.
      const key = name !== null ? name : "*";
      if (left.what?.kind === "variable" && typeof left.what.name === "string") {
        ctx.keyCb.set(left.what.name + "\0" + key,
          union(ctx.keyCb.get(left.what.name + "\0" + key) || [], cbs));
        globalKeyCb.set(left.what.name + "\0" + key,
          union(globalKeyCb.get(left.what.name + "\0" + key) || [], cbs));
      }
      if (name !== null)
        globalKeyCb.set("\0" + name,
          union(globalKeyCb.get("\0" + name) || [], cbs));
    }
    if (left.kind === "propertylookup" || left.kind === "nullsafepropertylookup") {
      // Magic __set: $o->x = $secret runs __set('x', $secret).
      const classes = left.what?.kind === "variable"
        ? union(ctx.classEnv.get(left.what.name) || [],
            varClass.get(left.what.name) || []) : new Set();
      let viaSet = false;
      for (const cls of classes)
        if (cls && functions.has(`php:${cls}::__set`)) {
          viaSet = true;
          callSummary(ctx, n, `php:${cls}::__set`,
            [new Set(), right], "__set()", []);
        }
      if (!viaSet && !classes.size && functions.has("phpmethod:__set"))
        callSummary(ctx, n, "phpmethod:__set", [new Set(), right],
          "__set()", []);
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
    if (left.what?.kind === "variable" && typeof left.what.name === "string")
      recordKeyAffine(ctx, left.what.name, name, n.right, right);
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
      if (k && isSensitiveName(k)) t = taintForName(k);
      else if (k && n.right.kind === "variable" && typeof n.right.name === "string")
        t = ctx.keyEnv.get(n.right.name + "\0" + k) || right;
      if (v.kind === "variable" && typeof v.name === "string") {
        setVar(v.name, t);
        const kf = k && n.right.kind === "variable" &&
          typeof n.right.name === "string"
          ? ctx.keyAffineEnv.get(n.right.name + "\0" + k) : undefined;
        if (kf) ctx.affineEnv.set(v.name, cloneAffine(kf));
        else if (t.has("cost")) ctx.affineEnv.set(v.name, null);
        else ctx.affineEnv.delete(v.name);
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
  if (what.kind === "offsetlookup" || what.kind === "retif" ||
      what.kind === "match" ||
      (what.kind === "bin" && ["??", "||", "&&"].includes(what.type))) {
    // $a[0](...) container closure, ternary/match callback identity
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
    // Magic __call/__callStatic: an unknown method runs
    // __call($name, $args) with the argument array tainted.
    const magic = what.kind === "staticlookup" ? "__callstatic" : "__call";
    let magicVia = null;
    for (const cls of classes)
      if (cls && functions.has(`php:${cls}::${magic}`))
        magicVia = union(magicVia || [], callSummary(ctx, n,
          `php:${cls}::${magic}`, [new Set(), union(...argTaints)],
          `${magic}()`, []) || []);
    if (!magicVia && !classes.size && functions.has("phpmethod:" + magic))
      magicVia = callSummary(ctx, n, "phpmethod:" + magic,
        [new Set(), union(...argTaints)], `${magic}()`, []);
    if (magicVia) via = union(via || [], magicVia);
    if (via) return via;
    if (isSensitiveName(method)) return taintForName(method);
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
        if (k) {
          const t = phpEval(ctx, item.value);
          ctx.env.set(k, t);
          recordAffine(ctx, k, item.value, t);
        }
      }
    else {
      if (args[0]?.kind === "variable" && typeof args[0].name === "string") {
        for (const [k, v] of ctx.keyEnv)
          if (k.startsWith(args[0].name + "\0"))
            ctx.env.set(k.slice(args[0].name.length + 1), v);
        for (const [k, v] of ctx.keyAffineEnv)
          if (k.startsWith(args[0].name + "\0"))
            ctx.affineEnv.set(k.slice(args[0].name.length + 1),
                              cloneAffine(v));
      }
      // Unknown extract keys can overwrite any variable with
      // a cost-derived value: provenance becomes unknown.
      if ((argTaints[0] || new Set()).has("cost"))
        for (const k of [...ctx.affineEnv.keys()])
          ctx.affineEnv.set(k, null);
      ctx.env.set("\0extracted",
        union(ctx.env.get("\0extracted"), argTaints[0] || []));
    }
    return new Set();
  }
  if (short === "array_push" || short === "array_unshift") {
    const target = args[0];
    for (let i = 1; i < args.length; i++) {
      const itemCbs = phpCallbackKeys(ctx, args[i]);
      if (target?.kind === "variable" && typeof target.name === "string") {
        ctx.env.set(target.name,
          union(phpVarTaint(ctx, target.name), argTaints[i] || []));
        recordKeyAffine(ctx, target.name, "*", args[i],
                        argTaints[i] || new Set());
        if (itemCbs.size) {
          ctx.keyCb.set(target.name + "\0*",
            union(ctx.keyCb.get(target.name + "\0*") || [], itemCbs));
          globalKeyCb.set(target.name + "\0*",
            union(globalKeyCb.get(target.name + "\0*") || [], itemCbs));
        }
      }
    }
    return new Set();
  }
  if (short === "filter_input" || short === "filter_input_array") {
    const type = args[0]?.name || "";
    if (/INPUT_COOKIE|INPUT_SESSION/.test(type)) return SRC;
    if (!args[1]) return SRC;
    return dynamicGetterTaint(ctx, args[1]);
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
  if ((PHP_SINK_FUNCS.has(short) &&
       !(short === "wp_die" &&
         !isGlobalWpFunction(ctx.file, ctx.namespace, what.name, "wp_die"))) ||
      /(^|_)(log|debug|trace)(_|$)/.test(short) ||
      /(tool_output|tool_result|llm_output)/.test(short))
    argTaints.forEach((t) => sink(ctx, n, t, `${short}() output/log/email/response`));
  if (short === "print_r" || short === "var_dump" || short === "var_export") {
    const returnsString = args[1]?.kind === "boolean" && args[1].value === true;
    if (!returnsString) argTaints.forEach((t) => sink(ctx, n, t, `${short}() output`));
    return union(...argTaints);
  }
  if (short === "session_id" || short === "wp_get_session_token" ||
      short === "wp_create_nonce") return SRC;
  // Dynamic getter keys fail closed: get_option($k) may read a
  // secret option, so only a provably non-sensitive literal key
  // (or a caller-resolved parameter key) is clean.
  if (["get_option", "get_site_option", "get_network_option",
       "get_transient", "get_site_transient", "getenv", "constant",
       "get_user_option"].includes(short))
    return args[0] ? dynamicGetterTaint(ctx, args[0]) : SRC;
  if (/^get_(post|user|term|comment|order)_meta$/.test(short))
    return args[1] ? dynamicGetterTaint(ctx, args[1]) : SRC;
  if (short === "getallheaders" || short === "apache_request_headers")
    return SRC; // header bag incl Authorization/Cookie
  if (short === "floatval" || short === "doubleval") {
    if (argTaints[0]?.has("src"))
      report(ctx.file, line(n), "float-money", `${short}() on a sensitive money value`);
    return argTaints[0] || new Set();
  }
  const fnKey = resolvePhpFunctionKey(ctx.file, ctx.namespace, what.name);
  const via = fnKey
    ? callSummary(ctx, n, fnKey, argTaints, `${short}()`, args) : null;
  if (via) return via;
  if (PHP_BOOL_FUNCS.has(short)) return new Set();
  if (/^wp_remote_(get|post|request|retrieve_)/.test(short) ||
      short === "curl_exec") return new Set(); // HTTP response: fresh data
  if (isSensitiveName(short)) return taintForName(short);
  return union(...argTaints);
}
function capPolarity(ctx, n) {
  if (!n) return null;
  if (n.kind === "unary" && n.type === "!") {
    const p = capPolarity(ctx, n.what);
    return p === "pos" ? "neg" : p === "neg" ? "pos" : null;
  }
  if (n.kind === "bin" && n.type === "&&") {
    const a = capPolarity(ctx, n.left), b = capPolarity(ctx, n.right);
    return (a === "pos" || b === "pos") && a !== "neg" && b !== "neg" ? "pos" : null;
  }
  if (n.kind === "bin" && (n.type === "===" || n.type === "==") &&
      ((n.right.kind === "boolean" && n.right.value === false) ||
       (n.left.kind === "boolean" && n.left.value === false))) {
    const p = capPolarity(ctx, n.right.kind === "boolean" ? n.left : n.right);
    return p === "pos" ? "neg" : p === "neg" ? "pos" : null;
  }
  if (n.kind === "call" && n.what?.kind === "name") {
    if (!isGlobalWpFunction(ctx.file, ctx.namespace, n.what.name,
                            "current_user_can")) return null;
    const cap = constStringPhp(n.arguments?.[0]);
    return cap && ADMIN_CAPS.has(cap) ? "pos" : null; // 'read' never excuses
  }
  return null;
}
// Definite exit: every path through the statement leaves, not
// merely some nested conditional return. "exit" leaves the
// function/request; "loop" is break/continue, which only skips
// the rest of a loop body. A call counts only when it is the
// global wp_die() or a helper whose every candidate body
// definitely exits (a local wp_die() impersonation, or a helper
// that only conditionally exits, never counts).
// A break/continue/return/throw in a finally block overrides
// whatever the try block was doing, including a guard return:
// try { return; } finally { break; } leaves the loop, not the
// function, so a sink after the loop is unguarded. Breaks
// inside a nested loop or switch only leave that construct.
function mayOverridePhp(n) {
  if (Array.isArray(n)) return n.some(mayOverridePhp);
  if (!n || typeof n !== "object" || !n.kind) return false;
  if (["break", "continue", "return", "throw", "exit", "die"]
      .includes(n.kind)) return true;
  if (["while", "do", "for", "foreach", "switch", "function",
       "class", "method", "closure", "arrowfunc"].includes(n.kind))
    return false;
  return Object.values(n).some((v) => Array.isArray(v)
    ? v.some(mayOverridePhp)
    : v && typeof v === "object" && v.kind && mayOverridePhp(v));
}
function mayOverrideJs(n) {
  if (Array.isArray(n)) return n.some(mayOverrideJs);
  if (!n || typeof n.type !== "string") return false;
  if (["BreakStatement", "ContinueStatement", "ReturnStatement",
       "ThrowStatement"].includes(n.type)) return true;
  if (["WhileStatement", "DoWhileStatement", "ForStatement",
       "ForOfStatement", "ForInStatement", "SwitchStatement",
       "FunctionDeclaration", "FunctionExpression",
       "ArrowFunctionExpression", "ClassDeclaration"].includes(n.type))
    return false;
  return Object.values(n).some((v) => Array.isArray(v)
    ? v.some(mayOverrideJs)
    : v && typeof v === "object" && v.type && mayOverrideJs(v));
}
function exitKindPhp(scope, n, returnCounts, seen = new Set()) {
  if (Array.isArray(n)) {
    for (const s of n) {
      const k = exitKindPhp(scope, s, returnCounts, seen);
      if (k) return k;
    }
    return null;
  }
  if (!n || typeof n !== "object" || !n.kind) return null;
  if (n.kind === "block" || n.kind === "program")
    return exitKindPhp(scope, n.children || [], returnCounts, seen);
  if (n.kind === "return") return returnCounts ? "exit" : null;
  if (["throw", "exit", "die"].includes(n.kind)) return "exit";
  if (["break", "continue"].includes(n.kind)) return "loop";
  if (n.kind === "if") {
    if (n.test?.kind === "boolean")
      return exitKindPhp(scope, n.test.value ? n.body : n.alternate,
                         returnCounts, seen);
    const a = exitKindPhp(scope, n.body, returnCounts, seen);
    const b = n.alternate
      ? exitKindPhp(scope, n.alternate, returnCounts, seen) : null;
    if (!a || !b) return null;
    return a === "loop" || b === "loop" ? "loop" : "exit";
  }
  if (n.kind === "try") {
    const fin = n.always
      ? exitKindPhp(scope, n.always, returnCounts, seen) : null;
    if (fin === "exit") return "exit";
    if (n.always && mayOverridePhp(n.always)) return null;
    const a = exitKindPhp(scope, n.body, returnCounts, seen);
    const catches = (n.catches || []).map((c) =>
      exitKindPhp(scope, c.body, returnCounts, seen));
    if (a && catches.every(Boolean))
      return a === "loop" || catches.includes("loop") ? "loop" : "exit";
    return fin;
  }
  if (["while", "do", "for", "foreach", "switch"].includes(n.kind)) {
    const body = n.kind === "switch"
      ? (n.body?.children || []).map((c) => c.body) : n.body;
    const always = n.kind === "do" ||
      (n.test?.kind === "boolean" && n.test.value);
    if (!always) return null;
    const k = exitKindPhp(scope, body, returnCounts, seen);
    return k === "exit" ? "exit" : null; // break only leaves the loop
  }
  if (n.kind === "expressionstatement") {
    const e = n.expression;
    if (e?.kind === "exit" || e?.kind === "die") return "exit";
    if (e?.kind === "call") {
      if (e.what?.kind === "name" &&
          isGlobalWpFunction(scope.file, scope.namespace, e.what.name,
                             "wp_die")) return "exit";
      const keys = helperKeysForCall({ ...scope, lang: "php" }, e);
      const candidates = keys.flatMap((k) => functions.get(k) || []);
      if (candidates.length && candidates.every((fn) =>
            definiteExitFn(fn, seen)))
        return "exit";
    }
  }
  return null;
}
function exitKindJs(scope, n, returnCounts, seen = new Set()) {
  if (Array.isArray(n)) {
    for (const s of n) {
      const k = exitKindJs(scope, s, returnCounts, seen);
      if (k) return k;
    }
    return null;
  }
  if (!n || typeof n.type !== "string") return null;
  if (n.type === "BlockStatement")
    return exitKindJs(scope, n.body || [], returnCounts, seen);
  if (n.type === "ReturnStatement") return returnCounts ? "exit" : null;
  if (n.type === "ThrowStatement") return "exit";
  if (["BreakStatement", "ContinueStatement"].includes(n.type))
    return "loop";
  if (n.type === "IfStatement") {
    if (n.test?.type === "Literal")
      return exitKindJs(scope, n.test.value ? n.consequent : n.alternate,
                        returnCounts, seen);
    const a = exitKindJs(scope, n.consequent, returnCounts, seen);
    const b = n.alternate
      ? exitKindJs(scope, n.alternate, returnCounts, seen) : null;
    if (!a || !b) return null;
    return a === "loop" || b === "loop" ? "loop" : "exit";
  }
  if (n.type === "TryStatement") {
    const fin = n.finalizer
      ? exitKindJs(scope, n.finalizer, returnCounts, seen) : null;
    if (fin === "exit") return "exit";
    if (n.finalizer && mayOverrideJs(n.finalizer)) return null;
    const a = exitKindJs(scope, n.block, returnCounts, seen);
    const b = n.handler
      ? exitKindJs(scope, n.handler.body, returnCounts, seen) : "exit";
    if (a && b) return a === "loop" || b === "loop" ? "loop" : "exit";
    return fin;
  }
  if (["WhileStatement", "DoWhileStatement", "ForStatement",
       "ForOfStatement", "ForInStatement", "SwitchStatement"]
      .includes(n.type)) {
    const always = n.type === "DoWhileStatement" ||
      (n.test?.type === "Literal" && n.test.value) ||
      (n.type === "ForStatement" && !n.test);
    if (!always) return null;
    const body = n.type === "SwitchStatement"
      ? n.cases.flatMap((c) => c.consequent) : n.body;
    const k = exitKindJs(scope, body, returnCounts, seen);
    return k === "exit" ? "exit" : null;
  }
  if (n.type === "ExpressionStatement" &&
      n.expression?.type === "CallExpression") {
    const keys = helperKeysForCall({ ...scope, lang: "js" }, n.expression);
    const candidates = keys.flatMap((k) => functions.get(k) || []);
    if (candidates.length && candidates.every((fn) =>
          definiteExitFn(fn, seen)))
      return "exit";
  }
  return null;
}
const definiteExitCache = new Map();
function definiteExitFn(fn, seen = new Set()) {
  if (definiteExitCache.has(fn)) return definiteExitCache.get(fn);
  if (seen.has(fn)) return false;
  const next = new Set([...seen, fn]);
  const out = fn.lang === "php"
    ? exitKindPhp(fn, fn.body, false, next) === "exit"
    : exitKindJs(fn, fn.body, false, next) === "exit";
  definiteExitCache.set(fn, out);
  return out;
}
const isExitStmt = (ctx, n) => exitKindPhp(
  { file: ctx.file, namespace: ctx.namespace, className: ctx.className },
  n, true) === "exit";
function phpBlock(ctx, stmts) {
  let guarded = ctx.guarded;
  // A guard branch that definitely leaves (exit) dominates
  // the rest of the block; a branch that definitely breaks
  // or continues dominates the rest of the enclosing loop
  // or switch body, but nothing after that construct.
  const branchLeaves = (branch) => {
    if (ctx.hasGoto) return false; // goto can jump past any guard
    const k = exitKindPhp(
      { file: ctx.file, namespace: ctx.namespace,
        className: ctx.className }, branch, true);
    return k === "exit" ||
      (k === "loop" && ((ctx.loopDepth || 0) > 0 ||
                        (ctx.switchDepth || 0) > 0));
  };
  for (const s of stmts || []) {
    phpStmt({ ...ctx, guarded }, s);
    // do { if (!cap) break 2; } while (...); sink in the outer
    // loop: the inner body runs at least once, and reaching
    // the sink proves the capability check passed.
    if (!ctx.hasGoto && (ctx.loopDepth || 0) > 0 && s.kind === "do") {
      const body = s.body?.kind === "block" ? s.body.children : [s.body];
      const breaksOut = (branch) => {
        const stmts2 = branch?.kind === "block"
          ? branch.children : [branch];
        return (stmts2 || []).some((x) => x?.kind === "break" &&
          Number(x.level?.value || 1) >= 2);
      };
      if ((body || []).some((x) => x?.kind === "if" &&
            capPolarity(ctx, x.test) === "neg" && breaksOut(x.body)))
        guarded = true;
    }
    if (s.kind === "if" && capPolarity(ctx, s.test) === "neg" &&
        branchLeaves(s.body))
      guarded = true; // non-admin path leaves; fallthrough is admin
    if (s.kind === "if" && capPolarity(ctx, s.test) === "pos" &&
        s.alternate && branchLeaves(s.alternate))
      guarded = true; // if (cap) {} else { return; } echo ...
  }
}
function recordReturnContainerPhp(ctx, expr) {
  const record = (key, valueNode) => {
    const cbs = phpCallbackKeys(ctx, valueNode);
    if (cbs.size)
      ctx.returnKeyCb.set(key,
        union(ctx.returnKeyCb.get(key) || [], cbs));
  };
  if (!expr) return;
  if (expr.kind === "array")
    expr.items.filter(Boolean).forEach((item, i) => {
      const k = item.key?.kind === "string" ? item.key.value
        : item.key?.kind === "number" ? String(item.key.value) : String(i);
      record(k, item.value);
    });
  else if (expr.kind === "variable" && typeof expr.name === "string") {
    for (const [k, v] of ctx.keyCb)
      if (k.startsWith(expr.name + "\0"))
        ctx.returnKeyCb.set(k.slice(expr.name.length + 1),
          union(ctx.returnKeyCb.get(k.slice(expr.name.length + 1)) || [], v));
  } else if (expr.kind === "retif") {
    recordReturnContainerPhp(ctx, expr.trueExpr || expr.test);
    recordReturnContainerPhp(ctx, expr.falseExpr);
  } else if (expr.kind === "match")
    (expr.arms || []).forEach((a) => recordReturnContainerPhp(ctx, a.body));
  else if (expr.kind === "call")
    for (const [k, v] of ctx.lastReturnKeyCb || [])
      ctx.returnKeyCb.set(k, union(ctx.returnKeyCb.get(k) || [], v));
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
      const pol = capPolarity(ctx, n.test);
      const pre = snapshot(ctx);
      phpStmt({ ...ctx, guarded: ctx.guarded ||
        (!ctx.hasGoto && pol === "pos") }, n.body);
      const thenSnap = snapshot(ctx);
      restore(ctx, snapshot({ ...ctx, ...pre }));
      if (n.alternate)
        phpStmt({ ...ctx, guarded: ctx.guarded ||
          (!ctx.hasGoto && pol === "neg") }, n.alternate);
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
        recordReturnContainerPhp(ctx, n.expr);
      }
      return;
    case "throw":
      sink(ctx, n, phpEval(ctx, n.what || n.expr), "thrown exception message");
      return;
    case "foreach": {
      const t = phpEval(ctx, n.source);
      const pre = snapshot(ctx);
      if (n.value?.kind === "variable") {
        ctx.env.set(n.value.name, t);
        if (t.has("cost")) ctx.affineEnv.set(n.value.name, null);
        else ctx.affineEnv.delete(n.value.name);
        if (n.source?.kind === "array") {
          const strs = new Set(), keys = new Set();
          for (const item of n.source.items.filter(Boolean)) {
            const v = constStringPhp(item.value);
            if (v !== null) strs.add(v);
            const k = item.key?.kind === "string" ? item.key.value : null;
            if (k !== null) keys.add(k);
          }
          if (strs.size) ctx.strEnv.set(n.value.name, strs);
          if (keys.size && n.key?.kind === "variable")
            ctx.strEnv.set(n.key.name, keys);
        }
        if (n.source?.kind === "variable" && n.key?.kind === "variable" &&
            ctx.arrayKeyStrs.has(n.source.name))
          ctx.strEnv.set(n.key.name, ctx.arrayKeyStrs.get(n.source.name));
      }
      if (n.key?.kind === "variable") ctx.env.set(n.key.name, t);
      phpStmt({ ...ctx, loopDepth: (ctx.loopDepth || 0) + 1 }, n.body);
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
        phpStmt({ ...ctx, switchDepth: (ctx.switchDepth || 0) + 1 },
                c.body);
        const caseSnap = snapshot(ctx);
        restore(ctx, snapshot({ ...ctx, ...joined }));
        mergeInto(ctx, joined, caseSnap);
        joined = snapshot(ctx);
      }
      restore(ctx, snapshot({ ...ctx, ...joined }));
      return;
    }
    case "while": case "do": case "for": {
      const pre = snapshot(ctx);
      for (const v of Object.values(n)) {
        if (Array.isArray(v)) v.forEach((c) => { if (c?.kind) phpStmt(ctx, c); });
        else if (v && typeof v === "object" && v.kind && v.kind !== "variable")
          phpStmt(v === n.body
            ? { ...ctx, loopDepth: (ctx.loopDepth || 0) + 1 } : ctx, v);
      }
      mergeInto(ctx, pre, snapshot(ctx));
      return;
    }
    case "try": {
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
      if (n.children)
        phpBlock({ ...ctx, namespace: (n.name || "").toLowerCase() },
          n.children);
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
  if (isSensitiveName(name)) return taintForName(name);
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
    if (ctx.consoleMethod.has(n.name)) set.add("jssink:console");
    return set;
  }
  if (n.type === "ArrowFunctionExpression" || n.type === "FunctionExpression") {
    jsEval(ctx, n);
    const k = ctx.lastClosure; ctx.lastClosure = null;
    return k ? new Set([k]) : new Set();
  }
  if (n.type === "ConditionalExpression")
    return union(jsCallbackKeys(ctx, n.consequent),
      jsCallbackKeys(ctx, n.alternate));
  if (n.type === "LogicalExpression")
    return union(jsCallbackKeys(ctx, n.left), jsCallbackKeys(ctx, n.right));
  if (n.type === "AssignmentExpression")
    return jsCallbackKeys(ctx, n.right);
  if (n.type === "SequenceExpression")
    return jsCallbackKeys(ctx, n.expressions[n.expressions.length - 1]);
  if (n.type === "CallExpression" && n.callee.type === "MemberExpression" &&
      jsPropName(n.callee) === "bind") {
    // o.run.bind(o) / console.log.bind(console)
    if (isConsoleMember(ctx, n.callee.object) ||
        (n.callee.object.type === "Identifier" &&
         ctx.consoleMethod.has(n.callee.object.name)))
      return new Set(["jssink:console"]);
    return jsCallbackKeys(ctx, n.callee.object);
  }
  if (n.type === "MemberExpression") {
    const prop = jsPropName(n);
    const base = n.object.type === "Identifier" ? n.object.name : null;
    let set = new Set();
    if (isConsoleMember(ctx, n)) set.add("jssink:console");
    if (base && prop !== null)
      set = union(set, ctx.keyCb.get(base + "\0" + prop) || [],
        globalKeyCb.get(base + "\0" + prop) || []);
    if (base) // pushed / dynamic-key entries live under "*"
      set = union(set, ctx.keyCb.get(base + "\0*") || [],
        globalKeyCb.get(base + "\0*") || []);
    if (!set.size && prop !== null)
      set = union(globalKeyCb.get("\0" + prop) || []);
    if (base && ctx.namespaceImports.has(base) && prop !== null) {
      // import * as ns / const ns = require(...): ns.show(...)
      set = union(set, exportedCb.get(prop) || []);
      if (functions.has("js:" + prop)) set.add("js:" + prop);
    }
    if (n.object.type === "CallExpression") {
      // make().f(...) returned container callback
      jsEval(ctx, n.object);
      if (prop !== null)
        set = union(set, ctx.lastReturnKeyCb.get(prop) || []);
      set = union(set, ctx.lastReturnKeyCb.get("*") || []);
      ctx.lastReturnKeyCb = new Map();
    }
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
    if (key === "jssink:console") {
      argTaints.forEach((t) => sink(ctx, node, t, "console method via callback"));
      out = union(out || []);
      continue;
    }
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
  if (node.type === "ConditionalExpression") {
    recordJsContainer(ctx, name, node.consequent);
    recordJsContainer(ctx, name, node.alternate);
    return;
  }
  if (node.type === "LogicalExpression") {
    recordJsContainer(ctx, name, node.left);
    recordJsContainer(ctx, name, node.right);
    return;
  }
  const entries = node.type === "ObjectExpression"
    ? node.properties.filter((x) => x.type === "Property")
        .map((x) => [String(x.key.name || x.key.value), x.value])
    : node.type === "ArrayExpression"
      ? node.elements.map((e, i) => [String(i), e]).filter(([, e]) => e)
      : [];
  for (const [k, v] of entries) {
    const vt = jsEval(ctx, v);
    ctx.keyEnv.set(name + "\0" + k,
      /(sell|retail|price)/i.test(k) && isProvableMarkup(ctx, v, vt)
        ? new Set() : vt);
    const canonName = ctx.containerCanon?.get(name) || name;
    if (canonName !== name)
      ctx.keyEnv.set(canonName + "\0" + k, ctx.keyEnv.get(name + "\0" + k));
    recordKeyAffine(ctx, name, k, v, vt);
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
      if (prop && isSensitiveName(prop)) return taintForName(prop);
      if (n.object.type === "Identifier" && prop) {
        const kt = ctx.keyEnv.get(n.object.name + "\0" + prop) ||
          ctx.keyEnv.get((ctx.containerCanon?.get(n.object.name) ||
                          n.object.name) + "\0" + prop) ||
          ctx.keyEnv.get(n.object.name + "\0*");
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
    case "TaggedTemplateExpression": {
      const argTaints = n.quasi.expressions.map((e) => jsEval(ctx, e));
      if (isConsoleMember(ctx, n.tag) ||
          (n.tag.type === "Identifier" && ctx.consoleMethod.has(n.tag.name))) {
        argTaints.forEach((t) => sink(ctx, n, t, "console tagged template"));
        return new Set();
      }
      const via = invokeJsCallbacks(ctx, n, jsCallbackKeys(ctx, n.tag),
        argTaints, n.quasi.expressions);
      return via ?? union(...argTaints);
    }
    case "JSXElement": case "JSXFragment": {
      // Rendered JSX is DOM output: {secret} in children or an
      // attribute value leaks like innerHTML.
      let t = new Set();
      const visitJsx = (x) => {
        if (!x || typeof x.type !== "string") return;
        if (x.type === "JSXExpressionContainer" &&
            x.expression?.type !== "JSXEmptyExpression") {
          const et = jsEval(ctx, x.expression);
          sink(ctx, x, et, "JSX rendered output");
          t = union(t, et);
          return;
        }
        for (const v of Object.values(x)) {
          if (Array.isArray(v)) v.forEach((c) => { if (c?.type) visitJsx(c); });
          else if (v && typeof v === "object" && v.type) visitJsx(v);
        }
      };
      visitJsx(n);
      return t;
    }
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
        className: ctx.className || null,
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
  if (isRequireCall(rhs)) ctx.namespaceImports.add(name);
}
const isRequireCall = (n) => n?.type === "CallExpression" &&
  n.callee?.type === "Identifier" && n.callee.name === "require";
function jsAssign(ctx, n) {
  const right = jsEval(ctx, n.right);
  const cbs = jsCallbackKeys(ctx, n.right);
  for (const k of ctx.lastCallCb || []) cbs.add(k);
  ctx.lastClosure = null; ctx.lastCallCb = new Set();
  if (n.left.type === "Identifier") {
    if (n.left.name === "location")
      sink(ctx, n, right, "navigation via location assignment");
    ctx.env.set(n.left.name, n.operator === "=" &&
      /(sell|retail|price)/i.test(n.left.name) &&
      isProvableMarkup(ctx, n.right, right)
      ? new Set()
      : n.operator === "=" ? right : union(jsVarTaint(ctx, n.left.name), right));
    if (n.operator === "=") {
      const strs = resolveKeyStrings(ctx, n.right);
      if (strs) ctx.strEnv.set(n.left.name, strs);
      else ctx.strEnv.delete(n.left.name);
      for (const [k, v] of ctx.lastReturnKeyCb || []) {
        ctx.keyCb.set(n.left.name + "\0" + k,
          union(ctx.keyCb.get(n.left.name + "\0" + k) || [], v));
        globalKeyCb.set(n.left.name + "\0" + k,
          union(globalKeyCb.get(n.left.name + "\0" + k) || [], v));
        globalKeyCb.set("\0" + k,
          union(globalKeyCb.get("\0" + k) || [], v));
      }
      ctx.lastReturnKeyCb = new Map();
    }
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
      if (n.right?.type === "Identifier")
        ctx.containerCanon.set(n.left.name,
          ctx.containerCanon.get(n.right.name) || n.right.name);
      else ctx.containerCanon.delete(n.left.name);
      recordJsContainer(ctx, n.left.name, n.right);
    }
    noteConsoleBinding(ctx, n.left.name, n.right);
    recordAffine(ctx, n.left.name, n.right, right, n.operator);
    moneyAssignCheck(ctx, n.left.name, n.right, right);
  } else if (n.left.type === "MemberExpression") {
    const prop = jsPropName(n.left);
    const objProp = n.left.object.type === "MemberExpression"
      ? (n.left.object.computed ? constStringJs(n.left.object.property)
                                : n.left.object.property.name) : null;
    if (["innerHTML", "outerHTML", "textContent", "innerText"].includes(prop))
      sink(ctx, n, right, `DOM insertion via .${prop}`);
    if (objProp === "dataset") sink(ctx, n, right, "DOM insertion via dataset");
    if (prop === "href")
      sink(ctx, n, right, "navigation via href assignment");
    if ((prop === "hash" || prop === "search") &&
        (n.left.object.name === "location" || objProp === "location"))
      sink(ctx, n, right, `navigation via location.${prop}`);
    if (prop === "location" && n.left.object.type === "Identifier" &&
        ctx.windowAlias.has(n.left.object.name))
      sink(ctx, n, right, "navigation via window.location assignment");
    if (prop !== null && prop !== undefined) propEnv.set(prop, n.operator === "=" ? right
      : union(propEnv.get(prop) || [], right));
    // CommonJS exports: exports.show = fn / module.exports.show = fn
    const isExportsObj = n.left.object.type === "Identifier" &&
      n.left.object.name === "exports";
    const isModuleExports = n.left.object.type === "MemberExpression" &&
      jsPropName(n.left.object) === "exports" &&
      n.left.object.object?.name === "module";
    if ((isExportsObj || isModuleExports) && prop) {
      exportedEnv.set(prop, right);
      if (cbs.size)
        exportedCb.set(prop, union(exportedCb.get(prop) || [], cbs));
    }
    if (isModuleExports && prop === null) { /* module.exports[k] */ }
    if (n.left.object.type === "Identifier") {
      // Container mutation taints the container itself, including
      // dynamic-key mutation o[k] = secret.
      ctx.env.set(n.left.object.name,
        union(jsVarTaint(ctx, n.left.object.name), right));
      const key = prop !== null && prop !== undefined ? prop : "*";
      if (prop !== null && prop !== undefined) {
        ctx.keyEnv.set(n.left.object.name + "\0" + prop, right);
        const canonName = ctx.containerCanon?.get(n.left.object.name) ||
          n.left.object.name;
        ctx.keyEnv.set(canonName + "\0" + prop, right);
      }
      recordKeyAffine(ctx, n.left.object.name, prop, n.right, right);
      if (cbs.size) {
        ctx.keyCb.set(n.left.object.name + "\0" + key,
          union(ctx.keyCb.get(n.left.object.name + "\0" + key) || [], cbs));
        globalKeyCb.set(n.left.object.name + "\0" + key,
          union(globalKeyCb.get(n.left.object.name + "\0" + key) || [], cbs));
        if (prop !== null && prop !== undefined)
          globalKeyCb.set("\0" + prop,
            union(globalKeyCb.get("\0" + prop) || [], cbs));
      }
    }
    // module.exports = { show } / module.exports = fn
    if (n.left.type === "MemberExpression" && prop === "exports" &&
        n.left.object?.name === "module") {
      if (n.right.type === "ObjectExpression")
        for (const pr of n.right.properties)
          if (pr.type === "Property") {
            const k = String(pr.key.name || pr.key.value);
            exportedEnv.set(k, jsEval(ctx, pr.value));
            const pcbs = jsCallbackKeys(ctx, pr.value);
            if (pcbs.size)
              exportedCb.set(k, union(exportedCb.get(k) || [], pcbs));
          }
      if (cbs.size)
        exportedCb.set("default", union(exportedCb.get("default") || [], cbs));
      exportedEnv.set("default", right);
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
      if (p.type === "RestElement") { bindPattern(ctx, p.argument, taint); continue; }
      const key = p.key?.name || p.key?.value;
      let t = key && isSensitiveName(key) ? taintForName(key) : taint;
      if (srcNode?.type === "Identifier" && key && !isSensitiveName(key)) {
        const kt = ctx.keyEnv.get(srcNode.name + "\0" + key);
        if (kt) t = kt;
        else if (!taint.has("src")) t = taint;
      }
      bindPattern(ctx, p.value, t);
      if (p.value.type === "Identifier" && key) {
        const kf = srcNode?.type === "Identifier"
          ? ctx.keyAffineEnv.get(srcNode.name + "\0" + key) : undefined;
        if (kf) ctx.affineEnv.set(p.value.name, cloneAffine(kf));
        else if (t.has("cost")) ctx.affineEnv.set(p.value.name, null);
        else ctx.affineEnv.delete(p.value.name);
      }
      if (p.value.type === "Identifier" && key) {
        const bound = p.value.name;
        // const { console: c } = window / { document: d } = window
        if (srcNode && ((srcNode.type === "Identifier" &&
              ctx.windowAlias.has(srcNode.name)) ||
            (srcNode.type === "MemberExpression" &&
             ctx.windowAlias.has(srcNode.object?.name)))) {
          if (key === "console") ctx.consoleAlias.add(bound);
          if (key === "document") ctx.docAlias.add(bound);
          if (key === "window" || key === "globalThis" || key === "self")
            ctx.windowAlias.add(bound);
          if (key === "localStorage" || key === "sessionStorage")
            ctx.env.set(bound, new Set());
        }
        if (isConsoleObject(ctx, srcNode)) ctx.consoleMethod.add(bound);
        if (srcNode?.type === "Identifier") {
          const kc = union(ctx.keyCb.get(srcNode.name + "\0" + key) || [],
            globalKeyCb.get(srcNode.name + "\0" + key) || []);
          if (kc.size) ctx.cbEnv.set(bound, kc);
          if (ctx.namespaceImports.has(srcNode.name)) {
            const ec = union(exportedCb.get(key) || []);
            if (functions.has("js:" + key)) ec.add("js:" + key);
            if (ec.size) ctx.cbEnv.set(bound, ec);
            if (exportedEnv.has(key)) ctx.env.set(bound, exportedEnv.get(key));
          }
        }
        if (isRequireCall(srcNode)) {
          // const { show } = require('./a.js')
          const ec = union(exportedCb.get(key) || []);
          if (functions.has("js:" + key)) ec.add("js:" + key);
          if (ec.size) ctx.cbEnv.set(bound, ec);
          if (exportedEnv.has(key)) ctx.env.set(bound, exportedEnv.get(key));
        }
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
              const k = pr.computed ? "*" : String(pr.key.name || pr.key.value);
              if (["innerHTML", "outerHTML", "textContent", "innerText"].includes(k))
                sink(ctx, n, jsEval(ctx, pr.value),
                  `DOM insertion via Object.assign .${k}`);
              if (target.type === "Identifier") {
                ctx.keyEnv.set(target.name + "\0" + k, jsEval(ctx, pr.value));
                const pcbs = jsCallbackKeys(ctx, pr.value);
                if (pcbs.size) {
                  ctx.keyCb.set(target.name + "\0" + k,
                    union(ctx.keyCb.get(target.name + "\0" + k) || [], pcbs));
                  globalKeyCb.set(target.name + "\0" + k,
                    union(globalKeyCb.get(target.name + "\0" + k) || [], pcbs));
                  if (k !== "*")
                    globalKeyCb.set("\0" + k,
                      union(globalKeyCb.get("\0" + k) || [], pcbs));
                }
              }
            }
        if (srcNode.type === "Identifier" && target.type === "Identifier")
          for (const [k, v] of ctx.keyCb)
            if (k.startsWith(srcNode.name + "\0")) {
              const entry = k.slice(srcNode.name.length + 1);
              ctx.keyCb.set(target.name + "\0" + entry,
                union(ctx.keyCb.get(target.name + "\0" + entry) || [], v));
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
      n.arguments.forEach((argNode, i) => {
        recordKeyAffine(ctx, obj.name, "*", argNode,
                        argTaints[i] || new Set());
        ctx.keyEnv.set(obj.name + "\0*",
          union(ctx.keyEnv.get(obj.name + "\0*") || [],
                argTaints[i] || []));
      });
      // a.push(fn) then a[0](...) / a[i](...): wildcard index entry.
      for (const argNode of n.arguments) {
        const cbs = jsCallbackKeys(ctx, argNode);
        if (cbs.size) {
          ctx.keyCb.set(obj.name + "\0*",
            union(ctx.keyCb.get(obj.name + "\0*") || [], cbs));
          globalKeyCb.set(obj.name + "\0*",
            union(globalKeyCb.get(obj.name + "\0*") || [], cbs));
        }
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
    if (prop === "open" && obj.type === "Identifier" &&
        ctx.windowAlias.has(obj.name))
      argTaints.forEach((t) => sink(ctx, n, t, "navigation via window.open()"));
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
    if (prop === "getItem" &&
        (obj.name === "localStorage" || obj.name === "sessionStorage" ||
         jsPropName(obj) === "localStorage" ||
         jsPropName(obj) === "sessionStorage"))
      return n.arguments[0] ? dynamicGetterTaint(ctx, n.arguments[0]) : SRC;
    const cbKeys = jsCallbackKeys(ctx, callee);
    const viaCb = invokeJsCallbacks(ctx, n, cbKeys, argTaints, n.arguments);
    if (viaCb) return viaCb;
    const via = prop ? callSummary(ctx, n, "jsmethod:" + prop, argTaints,
      `.${prop}()`, n.arguments) : null;
    if (via) return via;
    if (prop && isSensitiveName(prop)) return taintForName(prop);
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
    if (isSensitiveName(callee.name)) return taintForName(callee.name);
    if (["Boolean", "isNaN", "isFinite"].includes(callee.name)) return new Set();
    return union(...argTaints);
  }
  jsEval(ctx, callee);
  return union(...argTaints);
}
function recordReturnContainerJs(ctx, expr) {
  if (!expr) return;
  const record = (key, valueNode) => {
    const cbs = jsCallbackKeys(ctx, valueNode);
    if (cbs.size)
      ctx.returnKeyCb.set(key, union(ctx.returnKeyCb.get(key) || [], cbs));
  };
  if (expr.type === "ObjectExpression") {
    for (const pr of expr.properties)
      if (pr.type === "Property")
        record(pr.computed ? "*" : String(pr.key.name || pr.key.value),
          pr.value);
  } else if (expr.type === "ArrayExpression")
    expr.elements.forEach((e, i) => { if (e) record(String(i), e); });
  else if (expr.type === "Identifier") {
    for (const [k, v] of ctx.keyCb)
      if (k.startsWith(expr.name + "\0"))
        ctx.returnKeyCb.set(k.slice(expr.name.length + 1),
          union(ctx.returnKeyCb.get(k.slice(expr.name.length + 1)) || [], v));
  } else if (expr.type === "ConditionalExpression") {
    recordReturnContainerJs(ctx, expr.consequent);
    recordReturnContainerJs(ctx, expr.alternate);
  } else if (expr.type === "LogicalExpression") {
    recordReturnContainerJs(ctx, expr.left);
    recordReturnContainerJs(ctx, expr.right);
  } else if (expr.type === "CallExpression")
    for (const [k, v] of ctx.lastReturnKeyCb || [])
      ctx.returnKeyCb.set(k, union(ctx.returnKeyCb.get(k) || [], v));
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
          ctx.env.set(d.id.name,
            /(sell|retail|price)/i.test(d.id.name) && d.init &&
            isProvableMarkup(ctx, d.init, t) ? new Set() : t);
          const strs = d.init ? resolveKeyStrings(ctx, d.init) : null;
          if (strs) ctx.strEnv.set(d.id.name, strs);
          for (const [k, v] of ctx.lastReturnKeyCb || []) {
            ctx.keyCb.set(d.id.name + "\0" + k,
              union(ctx.keyCb.get(d.id.name + "\0" + k) || [], v));
            globalKeyCb.set(d.id.name + "\0" + k,
              union(globalKeyCb.get(d.id.name + "\0" + k) || [], v));
            globalKeyCb.set("\0" + k,
              union(globalKeyCb.get("\0" + k) || [], v));
          }
          ctx.lastReturnKeyCb = new Map();
          noteConsoleBinding(ctx, d.id.name, d.init);
          if (cbs.size) ctx.cbEnv.set(d.id.name, cbs);
          if (d.init?.type === "Identifier")
            ctx.containerCanon.set(d.id.name,
              ctx.containerCanon.get(d.init.name) || d.init.name);
          else ctx.containerCanon.delete(d.id.name);
          recordJsContainer(ctx, d.id.name, d.init);
          if (d.init?.type === "Literal" && typeof d.init.value === "number") {
            ctx.numEnv.set(d.id.name, new Set([d.init.value]));
            moneyLiteralPairCheck(ctx, d);
          }
          recordAffine(ctx, d.id.name, d.init, t);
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
        recordReturnContainerJs(ctx, n.argument);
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
        if (s.type === "ImportNamespaceSpecifier") {
          ctx.namespaceImports.add(s.local.name);
          for (const [k, v] of exportedCb)
            ctx.keyCb.set(s.local.name + "\0" + k,
              union(ctx.keyCb.get(s.local.name + "\0" + k) || [], v));
          for (const [k, v] of exportedEnv)
            ctx.keyEnv.set(s.local.name + "\0" + k, v);
          continue;
        }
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
// Markup declassification is strict: only a supplier-cost-derived
// value marked up by a factor strictly above 1 (or a positive
// addition on top of cost / a provable markup) becomes retail.
// Exact cost (factor 1) and non-cost secrets (api_key * 2) never
// declassify.
function exprHasNonCostSecret(ctx, n) {
  let bad = false;
  const visit = (x) => {
    if (!x || typeof x !== "object" || bad) return;
    const name = x.kind === "variable" && typeof x.name === "string" ? x.name
      : x.type === "Identifier" ? x.name : null;
    if (name) {
      const t = ctx.lang === "php" ? phpVarTaint(ctx, name)
        : jsVarTaint(ctx, name);
      if (t.has("src") && !t.has("cost")) bad = true;
      if (isSensitiveName(name) && !isCostName(name)) bad = true;
    }
    const key = x.kind === "offsetlookup" && x.offset?.kind === "string"
      ? x.offset.value
      : x.kind === "propertylookup" ? x.offset?.name
      : x.type === "MemberExpression" ? jsPropName(x) : null;
    if (key && isSensitiveName(key) && !isCostName(key)) bad = true;
    for (const v of Object.values(x)) {
      if (Array.isArray(v)) v.forEach(visit);
      else if (v && typeof v === "object") visit(v);
    }
  };
  visit(n);
  return bad;
}
const affineEqual = (a, b) => a && b && a.lo === b.lo && a.hi === b.hi &&
  a.coeff.size === b.coeff.size &&
  [...a.coeff].every(([k, v]) => b.coeff.get(k) === v);
const cloneAffine = (a) => a
  ? { coeff: new Map(a.coeff), lo: a.lo, hi: a.hi } : null;
// Constant term is an interval [lo, hi]: branch-joined
// numerics (discount -10 on one path, 10 on another) must
// declassify on the worst case, never the best.
// Affine provenance: an expression's form as coefficients of
// original supplier-cost atoms plus a constant, following
// assignments, aliases and container entries. An intermediate
// variable holding cost * 0.5 therefore contributes a 0.5
// coefficient, so retail = intermediate * 1.5 is a net 0.75
// and never declassifies; only a net factor above 1 (or cost
// plus a provably positive constant) is a markup. Unknown
// derived values (null form) never declassify.
function affineOfExpr(ctx, n) {
  if (!n) return null;
  const lit = (y) => y?.kind === "number" ? Number(y.value)
    : y?.type === "Literal" && typeof y.value === "number" ? y.value
    : y?.kind === "unary" && y.type === "-" ? -lit(y.what)
    : y?.type === "UnaryExpression" && y.operator === "-"
      ? -lit(y.argument) : null;
  const constOf = (y) => {
    const k = lit(y);
    if (k !== null && Number.isFinite(k)) return [k, k];
    const name = y?.kind === "variable" && typeof y.name === "string"
      ? y.name : y?.type === "Identifier" ? y.name : null;
    if (name && ctx.numEnv?.has(name) && !ctx.affineEnv?.has(name)) {
      const vals = [...ctx.numEnv.get(name)];
      if (vals.length && vals.every((v) => Number.isFinite(v)))
        return [Math.min(...vals), Math.max(...vals)];
    }
    return null;
  };
  const scale = (a, k) => ({
    coeff: new Map([...a.coeff].map(([m, v]) => [m, v * k])),
    lo: k >= 0 ? a.lo * k : a.hi * k,
    hi: k >= 0 ? a.hi * k : a.lo * k,
  });
  const k0 = constOf(n);
  if (k0 !== null) return { coeff: new Map(), lo: k0[0], hi: k0[1] };
  if (n.kind === "cast") return affineOfExpr(ctx, n.expr);
  if ((n.kind === "unary" && n.type === "-") ||
      (n.type === "UnaryExpression" && n.operator === "-")) {
    const a = affineOfExpr(ctx, n.what || n.argument);
    return a ? scale(a, -1) : null;
  }
  if ((n.kind === "unary" && n.type === "+") ||
      (n.type === "UnaryExpression" && n.operator === "+"))
    return affineOfExpr(ctx, n.what || n.argument);
  const op = n.type === "BinaryExpression" ? n.operator
    : n.kind === "bin" ? n.type : null;
  if (op && ["+", "-", "*", "/"].includes(op)) {
    const a = affineOfExpr(ctx, n.left), b = affineOfExpr(ctx, n.right);
    if (!a || !b) return null;
    if (op === "+" || op === "-") {
      const sign = op === "+" ? 1 : -1;
      const coeff = new Map(a.coeff);
      for (const [m, v] of b.coeff)
        coeff.set(m, (coeff.get(m) || 0) + sign * v);
      return { coeff,
        lo: a.lo + (sign > 0 ? b.lo : -b.hi),
        hi: a.hi + (sign > 0 ? b.hi : -b.lo) };
    }
    if (op === "*") {
      if (!a.coeff.size && a.lo === a.hi) return scale(b, a.lo);
      if (!b.coeff.size && b.lo === b.hi) return scale(a, b.lo);
      return null;
    }
    if (!b.coeff.size && b.lo === b.hi && b.lo !== 0)
      return scale(a, 1 / b.lo);
    return null;
  }
  // Variable: recorded provenance wins over the name; a
  // recorded null means derived-but-unknown, never a fresh
  // cost atom however the variable is named.
  const varName = n.kind === "variable" && typeof n.name === "string"
    ? n.name : n.type === "Identifier" ? n.name : null;
  if (varName) {
    if (ctx.affineEnv?.has(varName))
      return cloneAffine(ctx.affineEnv.get(varName));
    const t = ctx.lang === "php" ? phpVarTaint(ctx, varName)
      : jsVarTaint(ctx, varName);
    if (t.has("cost") || isCostName(varName))
      return { coeff: new Map([["var:" + varName, 1]]), lo: 0, hi: 0 };
    return null;
  }
  const key = n.kind === "offsetlookup" && n.offset?.kind === "string"
    ? n.offset.value
    : n.kind === "offsetlookup" && n.offset?.kind === "number"
      ? String(n.offset.value)
    : n.kind === "propertylookup" ||
      n.kind === "nullsafepropertylookup" ? n.offset?.name
    : n.type === "MemberExpression" ? jsPropName(n) : null;
  const base = n.what?.kind === "variable" ? n.what.name
    : n.object?.type === "Identifier" ? n.object.name
    : n.what?.name || n.object?.name || null;
  if (key && base) {
    const canonBase = ctx.containerCanon?.get(base) || base;
    const ck = canonBase + "\0" + key;
    if (ctx.keyAffineEnv?.has(ck))
      return cloneAffine(ctx.keyAffineEnv.get(ck));
    if (ctx.keyAffineEnv?.has(canonBase + "\0*"))
      return cloneAffine(ctx.keyAffineEnv.get(canonBase + "\0*"));
  }
  if (key && isCostName(key))
    return { coeff: new Map([["prop:" + (base || "?") + "." + key, 1]]),
             lo: 0, hi: 0 };
  if (base && key) {
    const t = ctx.lang === "php" ? phpVarTaint(ctx, base)
      : jsVarTaint(ctx, base);
    if (t.has("cost"))
      return { coeff: new Map([["prop:" + base + "." + key, 1]]),
               lo: 0, hi: 0 };
  }
  const nm = (n.what?.name || n.callee?.name || "");
  if (nm && isCostName(nm.split("\\").pop()))
    return { coeff: new Map([["call:" + nm.toLowerCase(), 1]]),
             lo: 0, hi: 0 };
  return null;
}
function recordAffine(ctx, name, expr, taint, operator = "=") {
  if (!name) return;
  if (operator === "=") {
    const form = affineOfExpr(ctx, expr);
    if (form && form.coeff.size) ctx.affineEnv.set(name, form);
    else if (taint?.has("cost")) ctx.affineEnv.set(name, null);
    else ctx.affineEnv.delete(name);
    return;
  }
  const prev = ctx.affineEnv.has(name)
    ? cloneAffine(ctx.affineEnv.get(name))
    : affineOfExpr(ctx, ctx.lang === "php"
        ? { kind: "variable", name } : { type: "Identifier", name });
  const rhs = affineOfExpr(ctx, expr);
  let form = null;
  if (prev && rhs) {
    if (operator === "+=" || operator === "-=") {
      const sign = operator === "+=" ? 1 : -1;
      const coeff = new Map(prev.coeff);
      for (const [m, v] of rhs.coeff)
        coeff.set(m, (coeff.get(m) || 0) + sign * v);
      form = { coeff,
        lo: prev.lo + (sign > 0 ? rhs.lo : -rhs.hi),
        hi: prev.hi + (sign > 0 ? rhs.hi : -rhs.lo) };
    } else if (operator === "*=" && !rhs.coeff.size &&
               rhs.lo === rhs.hi)
      form = { coeff: new Map([...prev.coeff].map(([m, v]) =>
                 [m, v * rhs.lo])),
               lo: rhs.lo >= 0 ? prev.lo * rhs.lo : prev.hi * rhs.lo,
               hi: rhs.lo >= 0 ? prev.hi * rhs.lo : prev.lo * rhs.lo };
    else if (operator === "/=" && !rhs.coeff.size &&
             rhs.lo === rhs.hi && rhs.lo !== 0)
      form = { coeff: new Map([...prev.coeff].map(([m, v]) =>
                 [m, v / rhs.lo])),
               lo: rhs.lo > 0 ? prev.lo / rhs.lo : prev.hi / rhs.lo,
               hi: rhs.lo > 0 ? prev.hi / rhs.lo : prev.lo / rhs.lo };
  }
  if (form && form.coeff.size) ctx.affineEnv.set(name, form);
  else if (taint?.has("cost") || ctx.affineEnv.has(name))
    ctx.affineEnv.set(name, null);
}
function recordKeyAffine(ctx, base, key, expr, taint) {
  if (!base) return;
  base = ctx.containerCanon?.get(base) || base;
  if (key === null || key === undefined) {
    // Dynamic-key write may overwrite any entry.
    for (const k of [...ctx.keyAffineEnv.keys()])
      if (k.startsWith(base + "\0")) ctx.keyAffineEnv.set(k, null);
    ctx.keyAffineEnv.set(base + "\0*", null);
    return;
  }
  const form = affineOfExpr(ctx, expr);
  if (key === "*" && ctx.keyAffineEnv.has(base + "\0*")) {
    const prev = ctx.keyAffineEnv.get(base + "\0*");
    if (!prev || !form || !affineEqual(prev, form)) {
      ctx.keyAffineEnv.set(base + "\0*", null);
      return;
    }
  }
  if (form && form.coeff.size)
    ctx.keyAffineEnv.set(base + "\0" + key, form);
  else if (taint?.has("cost"))
    ctx.keyAffineEnv.set(base + "\0" + key, null);
  else ctx.keyAffineEnv.delete(base + "\0" + key);
}
function isProvableMarkup(ctx, n, taint) {
  if (!n || !taint?.has("cost") || exprHasNonCostSecret(ctx, n))
    return false;
  const check = (x) => {
    if (!x) return false;
    if (x.kind === "cast") return check(x.expr);
    if (x.kind === "retif")
      return check(x.trueExpr || x.test) && check(x.falseExpr);
    if (x.type === "ConditionalExpression")
      return check(x.consequent) && check(x.alternate);
    const a = affineOfExpr(ctx, x);
    if (!a || !a.coeff.size) return false;
    const coeffs = [...a.coeff.values()];
    if (coeffs.some((v) => !(v >= 1))) return false;
    if (coeffs.some((v) => v > 1)) return a.lo >= 0;
    return a.lo > 0;
  };
  return check(n);
}
function moneyAssignCheck(ctx, name, rhs, taint) {
  if (!rhs) return;
  if (/(sell|retail|price)/i.test(name) && taint.has("src") &&
      !isProvableMarkup(ctx, rhs, taint))
    report(ctx.file, line(rhs), "sell-below-buy",
      `${name} derives from a sensitive value without a provable supplier-cost markup above cost`);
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
    entries.vendorcost ?? entries.vendorcostcents ?? entries.vendorprice ??
    entries.buyprice ?? entries.buypricecents ?? entries.costcents ??
    entries.providerprice ?? entries.cost;
  const sell = entries.retailprice ?? entries.retailpricecents ??
    entries.retailcents ?? entries.sellprice ?? entries.sellpricecents ??
    entries.sellcents ?? entries.price ?? entries.pricecents ??
    entries.retail;
  if (cost !== undefined && sell !== undefined && sell <= cost)
    report(ctx.file, line(n), "sell-below-buy",
      `literal sell price ${sell} is not above literal supplier cost ${cost}`);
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
    "wholesalecents", "costprice", "purchasecost", "vendorcost",
    "vendorcostcents", "buyprice", "buypricecents"]);
  const sell = pick(["retailprice", "retailpricecents", "retailcents",
    "sellprice", "sellpricecents", "sellcents"]);
  if (cost && sell && Math.min(...sell) <= Math.max(...cost))
    report(ctx.file, line(node), "sell-below-buy",
      `literal sell price ${Math.min(...sell)} is not above literal supplier cost ${Math.max(...cost)}`);
}
// Idempotency: an executed money UPDATE needs a dominating
// executed idempotency claim that actually gates it. A claim is
// an INSERT whose column list (or SET clause) carries an
// idempotency/claim key column: the word idempotent inside a
// log note, a SELECT, a string literal, or a
// short-circuit/ternary/conditional claim never waives.
// INSERT IGNORE plus an unconditional update does not waive:
// the update must be guarded by an affected-rows check on the
// claim (a definite early exit/rollback on failure, or the
// update inside the branch the check proves won), or the claim
// must land inside the same transaction after the update with
// an affected-rows rollback guard before COMMIT, or the UPDATE
// itself must be an atomic transition to a different state
// (pending to pending, or a bare WHERE idempotency_key, never
// waives). Claim helpers are resolved by body and class scope,
// whatever their name: an empty claim helper, or an unused
// claim method on another class, waives nothing; every
// candidate implementation must claim, and return its
// affected-rows result or definitely exit on a duplicate.
// Every function and the top level are judged in every run,
// changed list or not: CI judges the whole tree, so an
// untouched non-idempotent money function still fails.
// SQL string provenance sets are capped: repeated .= on a
// long HTML string must not explode combinatorially. Past
// the cap the set collapses to one unknown placeholder that
// still carries money words, so a money update stays judged
// and no atomic proof can rely on the collapsed string.
const capSqlSet = (set) => {
  let total = 0;
  for (const x of set) total += x.length;
  if (set.size <= 8 && total <= 4000) return set;
  const money = [...set].some((x) =>
    /(balance|amount_cents|wallet|ledger|credits?)/i.test(x));
  return new Set([money ? "UPDATE ? balance_cents ?" : " ? "]);
};
function sqlStringsPhp(n, vars) {
  if (!n) return new Set();
  const direct = constStringPhp(n);
  if (direct !== null) return new Set([direct]);
  if (n.kind === "variable" && typeof n.name === "string")
    return new Set(vars.get(n.name) || []);
  if (n.kind === "encapsed")
    return new Set([n.value.map((part) =>
      part.expression?.kind === "string" ? part.expression.value : " ? ")
      .join("")]);
  if (n.kind === "bin" && n.type === ".") {
    const a = sqlStringsPhp(n.left, vars), b = sqlStringsPhp(n.right, vars);
    if (!a.size && !b.size) return new Set();
    const out = new Set();
    for (const x of a.size ? a : [" ? "])
      for (const y of b.size ? b : [" ? "]) out.add(x + y);
    return capSqlSet(out);
  }
  if (n.kind === "retif")
    return union(sqlStringsPhp(n.trueExpr || n.test, vars),
      sqlStringsPhp(n.falseExpr, vars));
  if (n.kind === "match")
    return union(...(n.arms || []).map((a) => sqlStringsPhp(a.body, vars)));
  if (n.kind === "bin" && n.type === "??")
    return union(sqlStringsPhp(n.left, vars), sqlStringsPhp(n.right, vars));
  if (n.kind === "call") {
    // $wpdb->prepare(fmt, ...) / sprintf(fmt, ...): an argument
    // can inject SQL text (sprintf("... x=%s", "1 OR 1=1")), so
    // substitute every known argument string into the format;
    // unknown arguments become a ? placeholder that no atomic
    // proof can rely on.
    let out = sqlStringsPhp(n.arguments?.[0], vars);
    for (const arg of (n.arguments || []).slice(1)) {
      const vals = sqlStringsPhp(arg, vars);
      const next = new Set();
      for (const fmt of out)
        for (const v of vals.size ? vals : [" ? "])
          next.add(fmt.replace(/%[sdif]/, () => v));
      out = capSqlSet(next);
    }
    return out;
  }
  if (n.kind === "cast") return sqlStringsPhp(n.expr, vars);
  return new Set();
}
function sqlStringsJs(n, vars) {
  if (!n) return new Set();
  const direct = constStringJs(n);
  if (direct !== null) return new Set([direct]);
  if (n.type === "TemplateLiteral") {
    let out = new Set([n.quasis[0]?.value.cooked || ""]);
    n.expressions.forEach((expr, i) => {
      const vals = sqlStringsJs(expr, vars);
      const next = new Set();
      for (const prefix of out)
        for (const v of vals.size ? vals : [" ? "])
          next.add(prefix + v + (n.quasis[i + 1]?.value.cooked || ""));
      out = capSqlSet(next);
    });
    return out;
  }
  if (n.type === "Identifier") return new Set(vars.get(n.name) || []);
  if (n.type === "BinaryExpression" && n.operator === "+") {
    const a = sqlStringsJs(n.left, vars), b = sqlStringsJs(n.right, vars);
    if (!a.size && !b.size) return new Set();
    const out = new Set();
    for (const x of a.size ? a : [" ? "])
      for (const y of b.size ? b : [" ? "]) out.add(x + y);
    return capSqlSet(out);
  }
  if (n.type === "ConditionalExpression")
    return union(sqlStringsJs(n.consequent, vars),
      sqlStringsJs(n.alternate, vars));
  if (n.type === "LogicalExpression")
    return union(sqlStringsJs(n.left, vars), sqlStringsJs(n.right, vars));
  return new Set();
}
// Strip SQL comments (--, #, /* */) outside string literals:
// a fake assignment inside a comment (/* status='done' */)
// must never count as a SET, and a comment marker inside a
// literal must not eat the rest of the statement.
const stripSqlComments = (sql) => {
  const text = String(sql);
  let out = "", quote = null;
  for (let i = 0; i < text.length; i++) {
    const ch = text[i], next = text[i + 1] || "";
    if (quote) {
      out += ch;
      if (ch === quote && text[i - 1] !== "\\") quote = null;
      continue;
    }
    if (ch === "'" || ch === '"' || ch === "`") { quote = ch; out += ch; continue; }
    if (ch === "/" && next === "*") {
      const end = text.indexOf("*/", i + 2);
      out += " ";
      i = end < 0 ? text.length : end + 1;
      continue;
    }
    if ((ch === "-" && next === "-") || ch === "#") {
      const end = text.indexOf("\n", i);
      out += " ";
      i = end < 0 ? text.length : end - 1;
      continue;
    }
    out += ch;
  }
  return out;
};
const normalizeSql = (sql) => stripSqlComments(sql).trim();
function sqlVerb(sql) {
  const s = normalizeSql(sql);
  const m = s.match(/^(update|insert|replace|delete|select|start|begin|commit|rollback)\b/i);
  if (m) return m[1].toLowerCase();
  if (/^with\b/i.test(s)) {
    // WITH t AS (...) UPDATE/INSERT/REPLACE ... (main statement)
    const main = s.match(/\)\s*(update|insert|replace|delete)\b/i);
    if (main) return main[1].toLowerCase();
  }
  return null;
}
const isMoneySql = (sql) => {
  const verb = sqlVerb(sql);
  const money = /(balance|amount_cents|wallet|ledger|held_cents|available_cents|reserved_cents|funds_cents|\bcredits?\b)/i
    .test(normalizeSql(sql));
  if (!money) return false;
  if (verb === "update" || verb === "replace") return true;
  if (verb === "insert" && /on\s+duplicate\s+key\s+update/i.test(sql))
    return true;
  return false;
};
// Claim shape: INSERT INTO t (..., idempotency_key, ...) or
// INSERT INTO t SET idempotency_key = ... . A log insert that
// merely contains the word idempotent in a value or a note
// column is not a claim, whatever table it writes to.
const CLAIM_KEY_COLUMN =
  "(?:idempotency_key|idempotent_key|claim_key|dedupe_key|dedup_key|unique_key)";
const isClaimSql = (sql) => {
  if (sqlVerb(sql) !== "insert") return false;
  const s = normalizeSql(sql);
  const cols = s.match(
    /^\s*(?:with\b[\s\S]*?\)\s*)?insert\s+(?:ignore\s+)?into\s+[`"\w.$?]+\s*\(([^)]*)\)/i);
  if (cols && new RegExp(`(^|[,\\s])\`?${CLAIM_KEY_COLUMN}\`?\\s*(,|$)`, "i")
        .test(cols[1])) return true;
  return new RegExp(
    `insert\\s+(?:ignore\\s+)?into\\s+[\`"\\w.$?]+\\s+set\\b[^;]*\\b${CLAIM_KEY_COLUMN}\\s*=`,
    "i").test(s);
};
const isAtomicSql = (sql) => {
  // Atomic transition proof over the WHERE boolean structure:
  // every OR disjunct must itself prove the transition, an AND
  // needs one proving conjunct, NOT flips the atom it wraps,
  // and a tautology (1 = 1, status = status, TRUE) proves
  // nothing. A proving atom excludes the value being SET:
  // status = 'pending' / status <> 'done' / status IN (...)
  // without 'done' / status NOT IN (...) with 'done' /
  // claim_reference IS NULL while SET assigns it, or a
  // NOT EXISTS claim-key subquery. Anything unrecognised
  // fails closed. Same value on both sides and a bare
  // WHERE idempotency_key never waive.
  const s = normalizeSql(sql);
  const setAt = s.search(/\bset\b/i);
  const whereMatch = /\bwhere\b/i.exec(s);
  if (setAt < 0 || !whereMatch || whereMatch.index < setAt) {
    // No SET/WHERE (e.g. INSERT ... SELECT ... WHERE NOT
    // EXISTS claim): only a bare NOT EXISTS claim guard with
    // no OR anywhere outside the subquery proves anything.
    return new RegExp(
      `not\\s+exists\\s*\\(\\s*select\\b[\\s\\S]*?\\b${CLAIM_KEY_COLUMN}\\s*=`,
      "i").test(s) && !/\bor\b/i.test(
        s.replace(/\([\s\S]*\)/, ""));
  }
  const setPart = s.slice(setAt, whereMatch.index);
  let wherePart = s.slice(whereMatch.index + 5)
    .replace(/;[\s\S]*$/, "")
    .replace(/\b(order\s+by|group\s+by|limit|having|for\s+update)\b[\s\S]*$/i, "")
    .trim();
  // SET assignments: column -> literal value (or null marker).
  const splitCommas = (text) => {
    const parts = []; let depth = 0, quote = null, last = 0;
    for (let i = 0; i < text.length; i++) {
      const ch = text[i];
      if (quote) { if (ch === quote) quote = null; continue; }
      if (ch === "'" || ch === '"') quote = ch;
      else if (ch === "(") depth++;
      else if (ch === ")") depth--;
      else if (ch === "," && depth === 0) {
        parts.push(text.slice(last, i)); last = i + 1;
      }
    }
    parts.push(text.slice(last));
    return parts.map((x) => x.trim()).filter(Boolean);
  };
  const setVals = new Map();
  const setSelfRef = new Set();
  for (const part of splitCommas(setPart.replace(/^set\b/i, ""))) {
    const m = part.match(/^`?(\w+)`?\s*=\s*([\s\S]+)$/);
    if (!m) continue;
    const col = m[1].toLowerCase(), rhs = m[2].trim();
    const lit = rhs.match(/^'([^']*)'$/) || rhs.match(/^"([^"]*)"$/);
    if (lit) setVals.set(col, lit[1].toLowerCase());
    else if (/^null$/i.test(rhs)) setVals.set(col, "null");
    else if (/^(now\s*\(\s*\)|current_timestamp\b)/i.test(rhs) ||
             /^\d+(\.\d+)?$/.test(rhs))
      setVals.set(col, "\0nonnull");
    else setVals.set(col, "\0unknown");
    if (new RegExp(`\\b${col}\\b`, "i").test(rhs))
      setSelfRef.add(col);
  }
  const selfIncrement = /\b(\w+)\s*=\s*\1\s*[+-]/i.test(setPart);
  const claimRefSet = new RegExp(
    `\\b(?:${CLAIM_KEY_COLUMN}|claim_reference)\\s*=`, "i").test(setPart);
  // Split on a top-level keyword, respecting quotes and parens.
  const splitTop = (text, kw) => {
    const parts = []; let depth = 0, quote = null, last = 0;
    for (let i = 0; i < text.length; i++) {
      const ch = text[i];
      if (quote) { if (ch === quote) quote = null; continue; }
      if (ch === "'" || ch === '"') quote = ch;
      else if (ch === "(") depth++;
      else if (ch === ")") depth--;
      else if (depth === 0 &&
               text.slice(i, i + kw.length).toLowerCase() === kw &&
               !/[\w]/.test(text[i - 1] || " ") &&
               !/[\w]/.test(text[i + kw.length] || " ")) {
        parts.push(text.slice(last, i));
        i += kw.length - 1; last = i + 1;
      }
    }
    parts.push(text.slice(last));
    return parts.map((x) => x.trim()).filter(Boolean);
  };
  const stripParens = (text) => {
    let t = text.trim();
    while (t.startsWith("(") && t.endsWith(")")) {
      let depth = 0, quote = null, wraps = true;
      for (let i = 0; i < t.length; i++) {
        const ch = t[i];
        if (quote) { if (ch === quote) quote = null; continue; }
        if (ch === "'" || ch === '"') quote = ch;
        else if (ch === "(") depth++;
        else if (ch === ")" && --depth === 0 && i < t.length - 1)
          wraps = false;
      }
      if (!wraps) break;
      t = t.slice(1, -1).trim();
    }
    return t;
  };
  const atomProves = (raw) => {
    const t = stripParens(raw);
    // NOT EXISTS claim subquery (whole atom).
    if (new RegExp(
          `^not\\s+exists\\s*\\(\\s*select\\b[\\s\\S]*?\\b${CLAIM_KEY_COLUMN}\\s*=`,
          "i").test(t)) return true;
    const not = /^not\b\s*/i.exec(t);
    if (not) {
      const inner = stripParens(t.slice(not[0].length));
      // NOT (col = 'setvalue') / NOT (col IN (...setvalue...))
      // exclude the set value; NOT of anything else proves not.
      let m = inner.match(/^`?(\w+)`?\s*=\s*'([^']*)'$/i);
      if (m) return setVals.get(m[1].toLowerCase()) ===
        m[2].toLowerCase();
      m = inner.match(/^`?(\w+)`?\s+in\s*\(([^)]*)\)$/i);
      if (m) {
        const vals = [...m[2].matchAll(/'([^']*)'/g)]
          .map((x) => x[1].toLowerCase());
        const set = setVals.get(m[1].toLowerCase());
        return !!set && set !== "\0nonnull" && vals.includes(set);
      }
      return false;
    }
    let m = t.match(/^`?(\w+)`?\s*=\s*'([^']*)'$/i);
    if (m) {
      const set = setVals.get(m[1].toLowerCase());
      if (set && set !== "\0nonnull")
        return set !== m[2].toLowerCase();
      // Claim-reference shape: SET claim_reference = ?, state =
      // 'claimed' WHERE state = ? (parameterised old state),
      // absolute assignments only.
      return false;
    }
    m = t.match(/^`?(\w+)`?\s*(?:<>|!=)\s*'([^']*)'$/i);
    if (m) return setVals.get(m[1].toLowerCase()) ===
      m[2].toLowerCase();
    m = t.match(/^`?(\w+)`?\s+in\s*\(([^)]*)\)$/i);
    if (m) {
      const vals = [...m[2].matchAll(/'([^']*)'/g)]
        .map((x) => x[1].toLowerCase());
      const set = setVals.get(m[1].toLowerCase());
      return !!set && set !== "\0nonnull" && vals.length > 0 &&
        !vals.includes(set) &&
        // Every list entry must be a literal we read.
        vals.length === m[2].split(",").filter((x) => x.trim()).length;
    }
    m = t.match(/^`?(\w+)`?\s+not\s+in\s*\(([^)]*)\)$/i);
    if (m) {
      const vals = [...m[2].matchAll(/'([^']*)'/g)]
        .map((x) => x[1].toLowerCase());
      const set = setVals.get(m[1].toLowerCase());
      return !!set && set !== "\0nonnull" && vals.includes(set);
    }
    m = t.match(/^`?(\w+)`?\s+is\s+null$/i);
    if (m) {
      const col = m[1].toLowerCase();
      // SET assigns a non-null value to a column that must
      // currently be NULL: replay finds it non-NULL.
      const set = setVals.get(col);
      return !!set && set !== "null" && set !== "\0unknown" &&
        set !== "" && !setSelfRef.has(col);
    }
    // Parameterised old state with a claim-reference SET and
    // no self-increment (existing repair4 safe shape).
    m = t.match(/^`?(\w+)`?\s*=\s*(?:\?|%[sdif])$/i);
    if (m && claimRefSet && !selfIncrement) {
      const set = setVals.get(m[1].toLowerCase());
      return !!set && set !== "\0nonnull";
    }
    return false;
  };
  const proves = (text) => {
    const t = stripParens(text);
    const ors = splitTop(t, "or");
    if (ors.length > 1) return ors.every(proves);
    const ands = splitTop(t, "and");
    if (ands.length > 1) return ands.some(proves);
    return atomProves(t);
  };
  return wherePart.length > 0 && proves(wherePart);
};
const isTxSql = (sql) => /^(start\s+transaction|begin)\b/i.test(normalizeSql(sql));
const isCommitSql = (sql) => /^commit\b/i.test(normalizeSql(sql));
const isRollbackSql = (sql) => /^rollback\b/i.test(normalizeSql(sql));

// Guard tokens referenced by a test expression: variables and
// affected-rows properties ($c->affected_rows, $wpdb->rows_affected,
// result.affectedRows).
function guardTokensPhp(n, out = new Set()) {
  if (!n || typeof n !== "object") return out;
  if (n.kind === "variable" && typeof n.name === "string") out.add(n.name);
  if ((n.kind === "propertylookup" || n.kind === "nullsafepropertylookup") &&
      ["affected_rows", "rows_affected"].includes(n.offset?.name))
    out.add("affected:" + (n.what?.name || "?"));
  for (const v of Object.values(n)) {
    if (Array.isArray(v)) v.forEach((c) => guardTokensPhp(c, out));
    else if (v && typeof v === "object" && v.kind) guardTokensPhp(v, out);
  }
  return out;
}
function guardTokensJs(n, out = new Set()) {
  if (!n || typeof n.type !== "string") return out;
  if (n.type === "Identifier") out.add(n.name);
  if (n.type === "MemberExpression" &&
      ["affectedRows", "rowCount", "changes"].includes(jsPropName(n)))
    out.add("affected:" + (n.object?.name || "?"));
  for (const v of Object.values(n)) {
    if (Array.isArray(v)) v.forEach((c) => guardTokensJs(c, out));
    else if (v && typeof v === "object" && v.type) guardTokensJs(v, out);
  }
  return out;
}
// Guard polarity, relative to one claim: won means the test
// being true proves the claim won (update may run inside the
// branch); failed means a failed claim makes the test true
// (a definite exit in the branch means fallthrough won).
// Compound tests compose soundly: 1 !== $r && $flag does not
// exit on every failure, and $flag || 1 === $r does not prove
// the claim won. Atoms are only claim-result tokens, affected
// rows properties, or the claim call itself; any other value
// in the test is unknown, never a claim check.
function claimTokens(ev) {
  // Versioned proof tokens: resultVar@version and
  // affected:object@version as they stood at the claim.
  // Any later reassignment, mutation, alias overwrite,
  // container write, closure capture or second query bumps
  // the version, so a guard reading the overwritten value
  // can never match the claim token. No wildcard token:
  // an affected-rows read on some other object proves
  // nothing about this claim.
  const out = new Set();
  if (ev.resultToken) out.add(ev.resultToken);
  if (ev.affectedToken) out.add(ev.affectedToken);
  return out;
}
function guardPolarity(test, lang, claim, proof) {
  const tokens = claimTokens(claim);
  const aliases = proof?.aliases || new Map();
  let grew = true;
  while (grew) {
    grew = false;
    for (const [name, src] of aliases)
      if (!tokens.has(name) && [...src].some((t) => tokens.has(t))) {
        tokens.add(name); grew = true;
      }
  }
  const versioned = (raw) => {
    if (raw.startsWith("\0")) return raw;
    if (raw.startsWith("affected:")) {
      const obj = proof?.objCanon?.get(raw.slice(9)) || raw.slice(9);
      return `affected:${obj}@${proof?.epoch || 0}:` +
        `${proof?.objVersions?.get(obj) ?? 0}`;
    }
    return `${raw}@${proof?.epoch || 0}:` +
      `${proof?.versions?.get(raw) ?? 0}`;
  };
  const UNKNOWN = { won: false, failed: false };
  const atom = (n) => {
    if (!n) return false;
    if (claim.node && n === claim.node) return true;
    if (n.kind === "cast") return atom(n.expr);
    if ((n.kind === "unary" && n.type === "+") ||
        (n.type === "UnaryExpression" && n.operator === "+"))
      return atom(n.what || n.argument);
    const simple = lang === "php"
      ? ["variable", "propertylookup", "nullsafepropertylookup"]
          .includes(n.kind)
      : ["Identifier", "MemberExpression"].includes(n.type);
    if (!simple) return false;
    const ts = lang === "php" ? guardTokensPhp(n) : guardTokensJs(n);
    return [...ts].some((t) => tokens.has(versioned(t)));
  };
  const litOf = (n) => lang === "php"
    ? (n?.kind === "number" ? Number(n.value)
       : n?.kind === "boolean" ? n.value : null)
    : (n?.type === "Literal" &&
       (typeof n.value === "number" || typeof n.value === "boolean")
       ? n.value : null);
  const flip = { "<": ">", ">": "<", "<=": ">=", ">=": "<=",
                 "===": "===", "==": "==", "!==": "!==", "!=": "!=" };
  const compare = (op, k) => {
    if ((["===", "=="].includes(op) && (k === 1 || k === true)) ||
        (op === ">=" && k === 1) || (op === ">" && k === 0) ||
        (["!==", "!="].includes(op) && (k === 0 || k === false)))
      return { won: true, failed: false };
    if ((["!==", "!="].includes(op) && (k === 1 || k === true)) ||
        (["===", "=="].includes(op) && (k === 0 || k === false)) ||
        (op === "<" && k === 1) || (op === "<=" && k === 0))
      return { won: false, failed: true };
    return UNKNOWN;
  };
  const evalTest = (n) => {
    if (!n) return UNKNOWN;
    if (atom(n)) return { won: true, failed: false };
    if (lang === "php") {
      if (n.kind === "unary" && n.type === "!") {
        const p = evalTest(n.what);
        return { won: p.failed, failed: p.won };
      }
      if (n.kind === "call" &&
          (n.what?.name || "").toLowerCase() === "empty" &&
          atom(n.arguments?.[0]))
        return { won: false, failed: true };
      if (n.kind === "assign") return evalTest(n.right);
      if (n.kind === "bin" && ["&&", "and", "||", "or"].includes(n.type)) {
        const a = evalTest(n.left), b = evalTest(n.right);
        return ["&&", "and"].includes(n.type)
          ? { won: a.won || b.won, failed: a.failed && b.failed }
          : { won: a.won && b.won, failed: a.failed || b.failed };
      }
      if (n.kind === "bin" && flip[n.type]) {
        if (atom(n.left) && litOf(n.right) !== null)
          return compare(n.type, litOf(n.right));
        if (atom(n.right) && litOf(n.left) !== null)
          return compare(flip[n.type], litOf(n.left));
      }
      return UNKNOWN;
    }
    if (n.type === "UnaryExpression" && n.operator === "!") {
      const p = evalTest(n.argument);
      return { won: p.failed, failed: p.won };
    }
    if (n.type === "AssignmentExpression") return evalTest(n.right);
    if (n.type === "LogicalExpression" &&
        ["&&", "||"].includes(n.operator)) {
      const a = evalTest(n.left), b = evalTest(n.right);
      return n.operator === "&&"
        ? { won: a.won || b.won, failed: a.failed && b.failed }
        : { won: a.won && b.won, failed: a.failed || b.failed };
    }
    if (n.type === "BinaryExpression" && flip[n.operator]) {
      if (atom(n.left) && litOf(n.right) !== null)
        return compare(n.operator, litOf(n.right));
      if (atom(n.right) && litOf(n.left) !== null)
        return compare(flip[n.operator], litOf(n.left));
    }
    return UNKNOWN;
  };
  return evalTest(test);
}
const guardBranchPolarity = (guard, claim) => {
  const p = guardPolarity(guard.test, guard.lang, claim, guard.proof);
  return guard.negated ? { won: p.failed, failed: p.won } : p;
};
// Exit/rollback of a guard branch is computed lazily, only
// when the branch polarity actually matches a claim.
const guardExits = (g) => {
  if (!("exits" in g))
    g.exits = g.lang === "php"
      ? exitKindPhp(g.scopeFn, g.branch, true)
      : exitKindJs(g.scopeFn, g.branch, true);
  return g.exits;
};
const guardRollsBack = (g) => {
  if (!("rollsBack" in g))
    g.rollsBack = g.lang === "php"
      ? definiteRollbackPhp(g.branch) : definiteRollbackJs(g.branch);
  return g.rollsBack;
};
// Definite rollback: an unconditional rollback statement in the
// branch, not one nested inside a further condition.
function definiteRollbackPhp(n) {
  if (Array.isArray(n)) return n.some(definiteRollbackPhp);
  if (!n || typeof n !== "object" || !n.kind) return false;
  if (n.kind === "block" || n.kind === "program")
    return definiteRollbackPhp(n.children || []);
  if (n.kind === "if") {
    if (n.test?.kind === "boolean")
      return definiteRollbackPhp(n.test.value ? n.body : n.alternate);
    return definiteRollbackPhp(n.body) &&
      !!n.alternate && definiteRollbackPhp(n.alternate);
  }
  if (n.kind === "try")
    return definiteRollbackPhp(n.always) ||
      (definiteRollbackPhp(n.body) &&
       (n.catches || []).every((c) => definiteRollbackPhp(c.body)));
  if (n.kind === "expressionstatement" && n.expression?.kind === "call") {
    const e = n.expression;
    if ((e.what?.offset?.name || "").toLowerCase() === "rollback")
      return true;
    for (const sql of sqlStringsPhp(e.arguments?.[0], new Map()))
      if (isRollbackSql(sql)) return true;
    const fname = (e.what?.name || "").toLowerCase().split("\\").pop();
    if (["mysqli_query", "pg_query"].includes(fname))
      for (const sql of sqlStringsPhp(e.arguments?.[1], new Map()))
        if (isRollbackSql(sql)) return true;
  }
  return false;
}
function definiteRollbackJs(n) {
  if (Array.isArray(n)) return n.some(definiteRollbackJs);
  if (!n || typeof n.type !== "string") return false;
  if (n.type === "BlockStatement") return definiteRollbackJs(n.body || []);
  if (n.type === "IfStatement") {
    if (n.test?.type === "Literal")
      return definiteRollbackJs(n.test.value ? n.consequent : n.alternate);
    return definiteRollbackJs(n.consequent) &&
      !!n.alternate && definiteRollbackJs(n.alternate);
  }
  if (n.type === "TryStatement")
    return definiteRollbackJs(n.finalizer) ||
      (definiteRollbackJs(n.block) &&
       (!n.handler || definiteRollbackJs(n.handler.body)));
  if (n.type === "ExpressionStatement" &&
      n.expression?.type === "CallExpression") {
    const e = n.expression;
    if (e.callee?.type === "MemberExpression" &&
        (jsPropName(e.callee) || "").toLowerCase() === "rollback")
      return true;
    for (const sql of sqlStringsJs(e.arguments?.[0], new Map()))
      if (isRollbackSql(sql)) return true;
  }
  return false;
}

// Resolve a claim helper by body and class scope: calling it
// must execute a dominating claim insert in every candidate
// implementation (an unused claim method on another class, or
// an empty same-named method that could be the real dispatch,
// waives nothing), and every candidate must return its
// affected-rows result or definitely exit on a duplicate.
const claimHelperCache = new Map();
const claimHelperInProgress = new Set();
function claimHelperInfo(keys, seen = new Set()) {
  const uniq = [...new Set(keys || [])];
  const candidates = uniq.flatMap((k) => functions.get(k) || []);
  if (!candidates.length) return null;
  const cacheKey = uniq.join("|");
  if (claimHelperCache.has(cacheKey))
    return claimHelperCache.get(cacheKey);
  if (claimHelperInProgress.has(cacheKey)) return null;
  claimHelperInProgress.add(cacheKey);
  let info = { claim: true, exitsOnFail: true, returnsGuard: true };
  for (const fn of candidates) {
    if (seen.has(fn)) { info = null; break; }
    const { events, guards, aliases, hasGoto } = fn.lang === "php"
      ? moneyEventsPhp(fn, new Set([...seen, fn]))
      : moneyEventsJs(fn, new Set([...seen, fn]));
    if (hasGoto) { info = null; break; }
    const claim = events.find((e) => e.claim && !e.dead &&
      e.depth === 0 && !(e.path || []).length && !(e.loops || []).length);
    if (!claim) { info = null; break; }
    const exits = guards.some((g) => g.seq > claim.seq &&
      !(g.path || []).length &&
      guardBranchPolarity(g, claim).failed && guardExits(g) === "exit");
    const returns = fnReturnsClaimResult(
      fn, claim, aliases, new Set([...seen, fn]));
    if (!exits && !returns) { info = null; break; }
    info.exitsOnFail = info.exitsOnFail && exits;
    info.returnsGuard = info.returnsGuard && (exits || returns);
  }
  claimHelperInProgress.delete(cacheKey);
  claimHelperCache.set(cacheKey, info);
  return info;
}
function fnReturnsClaimResult(fn, claim, aliases, seen = new Set()) {
  const checkExpr = (n) => {
    if (!n) return false;
    if (claim.node && n === claim.node) return true;
    const sqls = fn.lang === "php"
      ? sqlStringsPhp(n.arguments?.[0], new Map())
      : sqlStringsJs(n.arguments?.[0], new Map());
    for (const sql of sqls) if (isClaimSql(sql)) return true;
    const keys = helperKeysForCall(fn, n);
    if (keys.length && claimHelperInfo(keys, seen)?.returnsGuard)
      return true;
    const p = guardPolarity(n, fn.lang, claim, aliases);
    return p.won && !p.failed;
  };
  // Only an unconditional return counts: a conditional early
  // return of a constant could report success on a duplicate.
  const stmts = fn.lang === "php"
    ? (Array.isArray(fn.body) ? fn.body : fn.body?.children || [])
    : (fn.body?.body || []);
  for (const s of stmts) {
    if (fn.lang === "php" && s.kind === "return")
      return checkExpr(s.expr);
    if (fn.lang === "js" && s.type === "ReturnStatement")
      return checkExpr(s.argument);
    let nestedReturn = false;
    if (fn.lang === "php")
      walkPhp(s, (x) => { if (x.kind === "return") nestedReturn = true; });
    else
      walkJs(s, (x) => {
        if (x.type === "ReturnStatement") nestedReturn = true;
      });
    if (nestedReturn) return false;
  }
  return false;
}
function helperKeysForCall(fn, n, varClasses = null) {
  if (!n) return [];
  if (fn.lang === "php" && n.kind === "call") {
    const what = n.what;
    if (["propertylookup", "nullsafepropertylookup", "staticlookup"]
        .includes(what?.kind)) {
      const method = (what.offset?.name ||
        constStringPhp(what.offset) || "").toLowerCase();
      if (!method) return [];
      let classes = null;
      if (what.kind === "staticlookup") {
        const cls = String(what.what?.name || "").toLowerCase();
        if (["self", "static"].includes(cls) && fn.className)
          classes = new Set([fn.className]);
        else if (cls && cls !== "parent")
          classes = new Set([cls.split("\\").pop()]);
      } else if (what.what?.kind === "variable" &&
                 typeof what.what.name === "string") {
        if (what.what.name === "this" && fn.className)
          classes = new Set([fn.className]);
        else if (varClasses?.get(what.what.name)?.size)
          classes = varClasses.get(what.what.name);
      } else if (what.what?.kind === "new" && what.what.what?.name) {
        classes = new Set([
          String(what.what.what.name).toLowerCase().split("\\").pop()]);
      }
      if (classes?.size)
        return [...classes].map((c) => `php:${c}::${method}`);
      return ["phpmethod:" + method];
    }
    const key = resolvePhpFunctionKey(fn.file, fn.namespace, what?.name);
    return key ? [key] : [];
  }
  if (fn.lang === "js" && n.type === "CallExpression") {
    if (n.callee?.type === "Identifier") return ["js:" + n.callee.name];
    if (n.callee?.type === "MemberExpression") {
      const prop = jsPropName(n.callee);
      if (!prop) return [];
      const obj = n.callee.object;
      let classes = null;
      if (obj?.type === "ThisExpression" && fn.className)
        classes = new Set([fn.className]);
      else if (obj?.type === "Identifier" &&
               varClasses?.get(obj.name)?.size)
        classes = varClasses.get(obj.name);
      else if (obj?.type === "NewExpression" && obj.callee?.name)
        classes = new Set([obj.callee.name]);
      else if (obj?.type === "Identifier" &&
               functions.has(`js:${obj.name}::${prop}`))
        classes = new Set([obj.name]);
      if (classes?.size)
        return [...classes].map((c) => `js:${c}::${prop}`);
      return ["jsmethod:" + prop];
    }
  }
  return [];
}

// Shallow definite exit for else-return dominance: direct
// return/throw/exit in the branch, or nested if/else where
// both sides shallow-exit (bounded depth; full exitKind on
// every if is quadratic on large functions).
const shallowExitPhp = (n, depth = 0) => {
  if (!n || depth > 3) return false;
  if (Array.isArray(n)) return n.some((x) => shallowExitPhp(x, depth));
  if (["return", "throw", "exit", "die"].includes(n.kind)) return true;
  if (n.kind === "block" || n.kind === "program")
    return shallowExitPhp(n.children || [], depth);
  if (n.kind === "if" && n.alternate)
    return shallowExitPhp(n.body, depth + 1) &&
      shallowExitPhp(n.alternate, depth + 1);
  if (n.kind === "expressionstatement" &&
      n.expression?.kind === "call" &&
      (n.expression.what?.name || "").toLowerCase() === "wp_die")
    return true;
  return false;
};
const shallowExitJs = (n, depth = 0) => {
  if (!n || depth > 3) return false;
  if (Array.isArray(n)) return n.some((x) => shallowExitJs(x, depth));
  if (["ReturnStatement", "ThrowStatement"].includes(n.type))
    return true;
  if (n.type === "BlockStatement")
    return shallowExitJs(n.body || [], depth);
  if (n.type === "IfStatement" && n.alternate)
    return shallowExitJs(n.consequent, depth + 1) &&
      shallowExitJs(n.alternate, depth + 1);
  return false;
};
function moneyEventsPhp(fn, seen = new Set()) {
  const events = [], guards = [];
  let vars = new Map();       // var -> Set of possible SQL strings
  let prepared = new Map();   // stmt var -> Set of SQL strings
  let varClasses = new Map(); // var -> Set of class names from new
  let aliases = new Map();    // var@epoch:version -> Set of proof tokens
  let versions = new Map();   // var -> version id
  let objVersions = new Map();// object var -> affected-rows version
  let refGroups = new Map();  // var -> Set of reference-linked vars
  let objCanon = new Map();   // var -> canonical object identity
  const pendingClosures = new Map(); // var -> by-ref captured names
  const canon = (name) => objCanon.get(name) || name;
  let epoch = 0;              // extract()/$$ invalidates everything
  let counter = 0;
  let seq = 0;
  const branchStack = [], loopStack = [];
  const branchExits = new Map();
  let hasGoto = false;
  const tokenOf = (name) =>
    `${name}@${epoch}:${versions.get(name) ?? 0}`;
  const affectedOf = (obj) =>
    `affected:${canon(obj)}@${epoch}:${objVersions.get(canon(obj)) ?? 0}`;
  const proofSnap = () => ({
    aliases: new Map([...aliases].map(([k, v]) => [k, new Set(v)])),
    versions: new Map(versions), objVersions: new Map(objVersions),
    objCanon: new Map(objCanon), epoch,
  });
  const invalidate = (name) => {
    if (!name || typeof name !== "string") { epoch++; return; }
    const group = refGroups.get(name) || new Set([name]);
    for (const member of group) versions.set(member, ++counter);
  };
  const invalidateObject = (name) => {
    if (!name) return;
    objVersions.set(canon(name), ++counter);
    for (const [k, v] of objCanon)
      if (v === canon(name)) versions.set(k, ++counter);
    versions.set(name, ++counter);
  };
  const cloneMap = (m) => new Map([...m].map(([k, v]) => [k, new Set(v)]));
  const snapshotVars = () => ({
    vars: cloneMap(vars), prepared: cloneMap(prepared),
    varClasses: cloneMap(varClasses), aliases: cloneMap(aliases),
    versions: new Map(versions), objVersions: new Map(objVersions),
    refGroups: cloneMap(refGroups), objCanon: new Map(objCanon), epoch,
  });
  const restoreVars = (snap) => {
    vars = snap.vars; prepared = snap.prepared;
    varClasses = snap.varClasses || new Map();
    aliases = snap.aliases || new Map();
    versions = snap.versions || new Map();
    objVersions = snap.objVersions || new Map();
    refGroups = snap.refGroups || new Map();
    objCanon = snap.objCanon || new Map();
    epoch = snap.epoch || 0;
  };
  const mergeVars = (a, b) => {
    const merge = (x, y) => {
      const out = new Map(x);
      for (const [k, v] of y) out.set(k, union(out.get(k) || [], v));
      return out;
    };
    vars = merge(a.vars, b.vars);
    prepared = merge(a.prepared, b.prepared);
    varClasses = merge(a.varClasses || new Map(), b.varClasses || new Map());
    refGroups = merge(a.refGroups || new Map(), b.refGroups || new Map());
    // Proof state joins conservatively: an alias survives only
    // if identical on both paths, and a version survives only
    // if both paths agree; anything else is a fresh unknown
    // version that matches no claim token.
    aliases = new Map();
    for (const [k, v] of a.aliases || []) {
      const w = (b.aliases || new Map()).get(k);
      if (w && v.size === w.size && [...v].every((t) => w.has(t)))
        aliases.set(k, new Set(v));
    }
    const mergeVersions = (x, y) => {
      const out = new Map();
      for (const k of new Set([...x.keys(), ...y.keys()]))
        out.set(k, x.get(k) === y.get(k) ? x.get(k) : ++counter);
      return out;
    };
    versions = mergeVersions(a.versions || new Map(),
                             b.versions || new Map());
    objVersions = mergeVersions(a.objVersions || new Map(),
                                b.objVersions || new Map());
    epoch = a.epoch === b.epoch ? a.epoch : ++counter;
    objCanon = new Map();
    for (const k of new Set([...(a.objCanon || new Map()).keys(),
                             ...(b.objCanon || new Map()).keys()]))
      objCanon.set(k, a.objCanon?.get(k) === b.objCanon?.get(k)
        ? a.objCanon.get(k) : k + "\0unknown" + (++counter));
  };
  const pushSql = (sqls, depth, dead, resultVar, objectVar, node = null) => {
    // Executing a statement sets affected rows to a fresh
    // version; the event token is that version, and any
    // later statement bumps it again.
    if (objectVar && sqls.size)
      objVersions.set(canon(objectVar), ++counter);
    for (const sql of sqls)
      events.push({ sql, depth, dead, seq: seq++, resultVar, objectVar, node,
        path: [...branchStack], loops: [...loopStack],
        resultToken: resultVar ? tokenOf(resultVar) : null,
        affectedToken: objectVar ? affectedOf(objectVar) : null,
        claim: isClaimSql(sql), money: isMoneySql(sql),
        tx: isTxSql(sql), commit: isCommitSql(sql),
        rollback: isRollbackSql(sql) });
  };
  const rootVar = (n) => {
    while (n && ["offsetlookup", "propertylookup",
                 "nullsafepropertylookup"].includes(n.kind))
      n = n.what;
    return n?.kind === "variable" && typeof n.name === "string"
      ? n.name : null;
  };
  const versionedTokens = (n) => new Set(
    [...guardTokensPhp(n)].map((t) => t.startsWith("affected:")
      ? affectedOf(t.slice(9)) : tokenOf(t)));
  // Alias proof only for positive single-source forms:
  // $ok = 1 === $r, $ok = $r, $ok = $c && 1 === $r. Forms
  // like $ok = $ok || true or $r = $c ? 1 : $r prove nothing
  // and record no alias.
  const positiveTokens = (n) => {
    if (!n) return null;
    if (["variable", "propertylookup", "nullsafepropertylookup"]
        .includes(n.kind)) return versionedTokens(n);
    if (n.kind === "cast") return positiveTokens(n.expr);
    if (n.kind === "unary" && n.type === "!") {
      const inner = n.what;
      if (inner?.kind === "call" &&
          (inner.what?.name || "").toLowerCase() === "empty")
        return positiveTokens(inner.arguments?.[0]);
      if (inner?.kind === "bin" &&
          ["!==", "!=", "===", "=="].includes(inner.type)) {
        const lit = (x) => x?.kind === "number" ? Number(x.value)
          : x?.kind === "boolean" ? x.value : null;
        const neg = (["!==", "!="].includes(inner.type) &&
                     [lit(inner.left), lit(inner.right)]
                       .some((v) => v === 1 || v === true)) ||
          (["===", "=="].includes(inner.type) &&
           [lit(inner.left), lit(inner.right)]
             .some((v) => v === 0 || v === false));
        if (neg) return versionedTokens(inner);
      }
      return null;
    }
    if (n.kind === "bin" && ["&&", "and"].includes(n.type)) {
      const a = positiveTokens(n.left), b = positiveTokens(n.right);
      if (!a && !b) return null;
      return union(a || [], b || []);
    }
    if (n.kind === "bin" &&
        ["===", "==", ">=", ">", "!==", "!="].includes(n.type)) {
      const lit = (x) => x?.kind === "number" ? Number(x.value)
        : x?.kind === "boolean" ? x.value : null;
      const vals = [lit(n.left), lit(n.right)];
      const positive =
        (["===", "=="].includes(n.type) &&
         vals.some((v) => v === 1 || v === true)) ||
        (n.type === ">=" && vals.includes(1)) ||
        (n.type === ">" && vals.includes(0)) ||
        (["!==", "!="].includes(n.type) &&
         vals.some((v) => v === 0 || v === false));
      return positive ? versionedTokens(n) : null;
    }
    return null;
  };
  const visitExpr = (n, depth, dead, resultVar = null) => {
    if (!n || typeof n !== "object" || !n.kind) return;
    if (n.kind === "closure") {
      // By-reference capture can mutate the captured proof
      // variable whenever the closure runs: invalidate now.
      for (const u of n.uses || [])
        if (u.byref && typeof u.name === "string") invalidate(u.name);
      return;
    }
    if (n.kind === "assignref") {
      const left = n.left, right = n.right;
      if (left?.kind === "variable" && typeof left.name === "string" &&
          right?.kind === "variable" && typeof right.name === "string") {
        const group = union(refGroups.get(left.name) || [left.name],
                            refGroups.get(right.name) || [right.name]);
        for (const member of group) refGroups.set(member, group);
        const tokens = versionedTokens(right);
        invalidate(left.name);
        if (tokens?.size) aliases.set(tokenOf(left.name), tokens);
      } else epoch++;
      visitExpr(right, depth, dead);
      return;
    }
    if (n.kind === "assign") {
      const left = n.left;
      if (left?.kind === "variable" && typeof left.name === "string" &&
          n.operator === "=") {
        const sqls = sqlStringsPhp(n.right, vars);
        if (sqls.size) vars.set(left.name, sqls);
        else vars.delete(left.name);
        if (n.right?.kind === "call" &&
            (n.right.what?.offset?.name || "").toLowerCase() === "prepare")
          prepared.set(left.name,
            sqlStringsPhp(n.right.arguments?.[0], vars));
        if (n.right?.kind === "call" &&
            (n.right.what?.name || "").toLowerCase() === "mysqli_prepare")
          prepared.set(left.name,
            sqlStringsPhp(n.right.arguments?.[1], vars));
        const tokens = positiveTokens(n.right);
        if (n.right?.kind === "variable" &&
            typeof n.right.name === "string")
          objCanon.set(left.name, canon(n.right.name));
        else objCanon.delete(left.name);
        pendingClosures.delete(left.name);
        if (n.right?.kind === "closure") {
          const captured = (n.right.uses || [])
            .filter((u) => u.byref && typeof u.name === "string")
            .map((u) => u.name);
          if (captured.length) pendingClosures.set(left.name, captured);
        } else if (n.right?.kind === "variable" &&
                   pendingClosures.has(n.right.name))
          pendingClosures.set(left.name,
            pendingClosures.get(n.right.name));
        if (n.right?.kind === "array")
          for (const item of n.right.items || [])
            if (item?.byRef && item.value?.kind === "variable" &&
                typeof item.value.name === "string") {
              const group = union(
                refGroups.get(left.name) || [left.name],
                refGroups.get(item.value.name) || [item.value.name]);
              for (const member of group) refGroups.set(member, group);
            }
        if (n.right?.kind === "variable" && n.right.byref) {
          // $a =& $b links both: writing either invalidates both.
          const group = union(refGroups.get(left.name) || [left.name],
                              refGroups.get(n.right.name) || [n.right.name]);
          for (const member of group) refGroups.set(member, group);
        }
        invalidate(left.name);
        if (tokens?.size) aliases.set(tokenOf(left.name), tokens);
        if (n.right?.kind === "new" && n.right.what?.name)
          varClasses.set(left.name, new Set([
            String(n.right.what.name).toLowerCase().split("\\").pop()]));
        else if (n.right?.kind === "variable" &&
                 varClasses.has(n.right.name))
          varClasses.set(left.name, new Set(varClasses.get(n.right.name)));
        else varClasses.delete(left.name);
        // Assigned closure: by-ref captures invalidate only
        // if the closure is called or escapes, not on define.
        if (n.right?.kind !== "closure")
          visitExpr(n.right, depth, dead, left.name);
        return;
      }
      // Compound string assignment updates the recorded SQL:
      // $sql .= " OR 1=1" must judge the final string, never
      // the stale atomic prefix. Unknown suffix becomes a ?
      // placeholder no atomic proof can rely on.
      if (left?.kind === "variable" && typeof left.name === "string" &&
          n.operator === ".=") {
        const prev = vars.get(left.name) || new Set([" ? "]);
        const add = sqlStringsPhp(n.right, vars);
        const out = new Set();
        for (const x of prev)
          for (const y of add.size ? add : [" ? "]) out.add(x + y);
        vars.set(left.name, capSqlSet(out));
      } else if (left?.kind === "variable" &&
                 typeof left.name === "string" && n.operator !== "=") {
        vars.delete(left.name);
        prepared.delete(left.name);
      }
      // Compound assignment, container/property write,
      // destructuring, variable-variable: the proof value
      // may change, so invalidate every written root.
      const roots = new Set();
      const collect = (x) => {
        if (!x || typeof x !== "object") return;
        const r = rootVar(x);
        if (r) roots.add(r);
        if (x.kind === "variable" && typeof x.name !== "string")
          epoch++;
        for (const v of Object.values(x)) {
          if (Array.isArray(v)) v.forEach(collect);
          else if (v && typeof v === "object" && v.kind) collect(v);
        }
      };
      collect(left);
      if (n.operator === "=" && left?.kind !== "variable") {
        // $box['ok'] = ... / $o->ok = ... also overwrites any
        // affected-rows proof held on that object.
        for (const r of roots) objVersions.set(r, ++counter);
      }
      visitExpr(n.right, depth, dead);
      for (const r of roots) invalidate(r);
      if (left?.kind !== "variable") visitExpr(left?.what, depth, dead);
      return;
    }
    if (["pre", "post"].includes(n.kind) &&
        ["+", "-"].includes(n.type)) {
      visitExpr(n.what, depth, dead);
      invalidate(rootVar(n.what));
      return;
    }
    if (n.kind === "bin" && ["&&", "||", "and", "or", "??"].includes(n.type)) {
      visitExpr(n.left, depth, dead);
      const litDead = n.left?.kind === "boolean" &&
        ((["&&", "and"].includes(n.type) && !n.left.value) ||
         (["||", "or"].includes(n.type) && !!n.left.value));
      const litLive = n.left?.kind === "boolean" &&
        ((["&&", "and"].includes(n.type) && !!n.left.value) ||
         (["||", "or"].includes(n.type) && !n.left.value));
      const pre = snapshotVars();
      if (!litLive) branchStack.push(`sc${seq}:${n.type}`);
      visitExpr(n.right, litLive ? depth : depth + 1, dead || litDead);
      if (!litLive) branchStack.pop();
      if (!litLive && !litDead) mergeVars(pre, snapshotVars());
      return;
    }
    if (n.kind === "retif") {
      visitExpr(n.test, depth, dead);
      const testDead = n.test?.kind === "boolean" && !n.test.value;
      const elseDead = n.test?.kind === "boolean" && !!n.test.value;
      const id = `tern${seq}`;
      const pre = snapshotVars();
      if (!elseDead && !testDead) branchStack.push(id + ":then");
      visitExpr(n.trueExpr || n.test,
        n.test?.kind === "boolean" && n.test.value ? depth : depth + 1,
        dead || testDead, resultVar);
      if (!elseDead && !testDead) branchStack.pop();
      const thenSnap = snapshotVars();
      restoreVars(pre);
      if (!elseDead && !testDead) branchStack.push(id + ":else");
      visitExpr(n.falseExpr,
        n.test?.kind === "boolean" && !n.test.value ? depth : depth + 1,
        dead || elseDead, resultVar);
      if (!elseDead && !testDead) branchStack.pop();
      mergeVars(thenSnap, snapshotVars());
      return;
    }
    if (n.kind === "match") {
      visitExpr(n.cond, depth, dead);
      const id = `match${seq}`;
      const pre = snapshotVars();
      let joined = pre;
      (n.arms || []).forEach((arm, i) => {
        restoreVars({
          vars: cloneMap(pre.vars), prepared: cloneMap(pre.prepared),
          varClasses: cloneMap(pre.varClasses),
          aliases: cloneMap(pre.aliases),
          versions: new Map(pre.versions),
          objVersions: new Map(pre.objVersions),
          refGroups: cloneMap(pre.refGroups),
          objCanon: new Map(pre.objCanon), epoch: pre.epoch,
        });
        branchStack.push(`${id}:arm${i}`);
        visitExpr(arm.body, depth + 1, dead, resultVar);
        branchStack.pop();
        const armSnap = snapshotVars();
        restoreVars(joined);
        mergeVars(joined, armSnap);
        joined = snapshotVars();
      });
      restoreVars(joined);
      return;
    }
    if (n.kind === "call") {
      const method = (n.what?.offset?.name || "").toLowerCase();
      const fname = (n.what?.name || "").toLowerCase().split("\\").pop();
      const objectVar = n.what?.what?.kind === "variable"
        ? n.what.what.name : null;
      if (["parse_str", "mb_parse_str"].includes(fname)) epoch++;
      if (fname === "extract" &&
          n.arguments?.[1]?.name !== "EXTR_SKIP") epoch++;
      if (n.what?.kind === "variable" &&
          pendingClosures.has(n.what.name)) {
        for (const name of pendingClosures.get(n.what.name))
          invalidate(name);
      }
      // Known by-reference parameters mutate their argument.
      const candidates = helperKeysForCall(fn, n, varClasses)
        .flatMap((k) => functions.get(k) || []);
      (n.arguments || []).forEach((a, i) => {
        if (a?.kind === "variable" && typeof a.name === "string" &&
            candidates.some((c) => c.byref?.[i]))
          invalidate(a.name);
      });
      const executing = ["query", "exec", "get_row", "get_var",
        "get_results", "get_col"].includes(method) ||
        ["mysqli_query", "pg_query", "mysql_query"].includes(fname);
      if (executing) {
        const sqlArg = fname.startsWith("mysqli") || fname.startsWith("pg_")
          ? n.arguments?.[1] : n.arguments?.[0];
        pushSql(sqlStringsPhp(sqlArg, vars), depth, dead,
          resultVar, objectVar, n);
      }
      if (method === "execute" && objectVar && prepared.has(objectVar))
        pushSql(prepared.get(objectVar), depth, dead, resultVar, objectVar, n);
      if (fname === "mysqli_stmt_execute" &&
          n.arguments?.[0]?.kind === "variable" &&
          prepared.has(n.arguments[0].name))
        pushSql(prepared.get(n.arguments[0].name), depth, dead,
          resultVar, null, n);
      if (["update", "replace", "insert"].includes(method) &&
          n.arguments?.[1]?.kind === "array") {
        const entriesOf = (arr) => (arr?.items || []).filter(Boolean)
          .map((i) => {
            const k = i.key?.kind === "string" ? i.key.value : null;
            if (!k) return null;
            const v = i.value?.kind === "string"
              ? "'" + String(i.value.value).replace(/'/g, "''") + "'"
              : i.value?.kind === "number" ? String(i.value.value) : "?";
            return [k, v];
          }).filter(Boolean);
        const dataEntries = entriesOf(n.arguments[1]);
        const whereEntries = entriesOf(n.arguments[2]);
        const dataKeys = dataEntries.map(([k]) => k);
        const table = constStringPhp(n.arguments[0]) || " ? ";
        const sql = `UPDATE ${table} SET ${dataEntries.map(([k, v]) => k + " = " + v).join(", ")}` +
          (whereEntries.length
            ? ` WHERE ${whereEntries.map(([k, v]) => k + " = " + v).join(" AND ")}` : "");
        if (objectVar) objVersions.set(canon(objectVar), ++counter);
        if (method === "replace" || method === "insert") {
          const verb = method === "replace" ? "REPLACE" : "INSERT";
          const isql = `${verb} INTO ${table} (${dataKeys.join(", ")}) VALUES (?)`;
          events.push({ sql: isql, depth, dead, seq: seq++, resultVar,
            objectVar, node: n, path: [...branchStack],
            loops: [...loopStack],
            resultToken: resultVar ? tokenOf(resultVar) : null,
            affectedToken: objectVar ? affectedOf(objectVar) : null,
            claim: isClaimSql(isql), money: isMoneySql(isql),
            tx: false, commit: false, rollback: false });
        } else
          events.push({ sql, depth, dead, seq: seq++, resultVar, objectVar,
            node: n, path: [...branchStack], loops: [...loopStack],
            resultToken: resultVar ? tokenOf(resultVar) : null,
            affectedToken: objectVar ? affectedOf(objectVar) : null,
            claim: false, money: isMoneySql(sql),
            tx: false, commit: false, rollback: false });
      }
      const info = claimHelperInfo(
        helperKeysForCall(fn, n, varClasses), seen);
      if (info)
        events.push({ sql: "INSERT idempotency claim (helper)", depth, dead,
          seq: seq++, resultVar, objectVar, node: n, claim: true,
          path: [...branchStack], loops: [...loopStack],
          resultToken: resultVar ? tokenOf(resultVar) : null,
          affectedToken: null,
          money: false,
          tx: false, commit: false, rollback: false,
          helperExits: info.exitsOnFail,
          helperReturns: info.returnsGuard });
      (n.arguments || []).forEach((a) => visitExpr(a, depth, dead));
      if (n.what?.what) visitExpr(n.what.what, depth, dead);
      // Unknown calls can write object properties and
      // by-reference parameters: invalidate argument proof.
      const exempt = executing ||
        ["prepare", "execute", "update", "insert", "replace",
         "sprintf", "isset", "empty", "count", "intval",
         "is_array", "is_string", "is_int", "is_numeric"]
          .includes(method || fname);
      if (!exempt)
        for (const a of n.arguments || []) {
          const root = rootVar(a);
          if (root) { invalidate(root); invalidateObject(root); }
        }
      return;
    }
    for (const v of Object.values(n)) {
      const skip = (c) => ["if", "while", "do", "for", "foreach",
        "switch", "case", "block", "try", "function", "class",
        "method", "arrowfunc"].includes(c.kind);
      if (Array.isArray(v)) v.forEach((c) => {
        if (c?.kind && !skip(c)) visitExpr(c, depth, dead);
      });
      else if (v && typeof v === "object" && v.kind && !skip(v))
        visitExpr(v, depth, dead);
    }
  };
  const visitStmt = (n, depth, dead) => {
    if (Array.isArray(n)) { n.forEach((c) => visitStmt(c, depth, dead)); return; }
    if (!n || typeof n !== "object" || !n.kind) return;
    if (["function", "class", "method", "arrowfunc"].includes(n.kind))
      return;
    if (n.kind === "closure") { visitExpr(n, depth, dead); return; }
    if (n.kind === "goto" || n.kind === "label") {
      hasGoto = true; return;
    }
    if (n.kind === "block" || n.kind === "program") {
      (n.children || []).forEach((c) => visitStmt(c, depth, dead));
      return;
    }
    if (n.kind === "unset") {
      (n.variables || []).forEach((v) => invalidate(rootVar(v)));
      return;
    }
    if (n.kind === "global" || n.kind === "static") {
      (n.items || []).forEach((i) => {
        if (i.name) invalidate(i.name);
        if (i.variable?.name) invalidate(i.variable.name);
      });
      return;
    }
    if (n.kind === "if") {
      const testStart = seq;
      const enclosingPath = [...branchStack];
      const enclosingLoops = [...loopStack];
      visitExpr(n.test, depth, dead);
      const tokens = guardTokensPhp(n.test);
      for (const e of events)
        if (e.claim && e.seq >= testStart && !e.resultVar) {
          e.resultVar = "\0guardcall" + testStart;
          e.resultToken = e.resultVar;
          tokens.add(e.resultVar);
        }
      const proof = proofSnap();
      const testDead = n.test?.kind === "boolean" && !n.test.value;
      const elseDead = n.test?.kind === "boolean" && !!n.test.value;
      const literal = testDead || elseDead;
      const id = `if${testStart}`;
      if (!literal && n.alternate)
        // Else-return dominance, computed lazily in
        // moneyFunctionCheck only for paths that matter.
        branchExits.set(id, { then: n.body, else: n.alternate,
                              lang: "php" });
      const bodyDepth = elseDead ? depth : depth + 1;
      const elseDepth = testDead ? depth : depth + 1;
      const pre = snapshotVars();
      const startSeq = seq;
      if (!literal) branchStack.push(id + ":then");
      visitStmt(n.body, bodyDepth, dead || testDead);
      if (!literal) branchStack.pop();
      if (tokens.size)
        guards.push({ test: n.test, lang: "php", negated: false, tokens,
          depth, seq: startSeq, endSeq: seq, branch: n.body, scopeFn: fn,
          proof, path: enclosingPath, loops: enclosingLoops,
          branchPath: literal ? enclosingPath
            : [...enclosingPath, id + ":then"] });
      const thenSnap = snapshotVars();
      restoreVars(pre);
      const elseStart = seq;
      if (n.alternate) {
        if (!literal) branchStack.push(id + ":else");
        visitStmt(n.alternate, elseDepth, dead || elseDead);
        if (!literal) branchStack.pop();
      }
      if (n.alternate && tokens.size)
        guards.push({ test: n.test, lang: "php", negated: true, tokens,
          depth, seq: elseStart, endSeq: seq, branch: n.alternate,
          scopeFn: fn, proof, path: enclosingPath,
          loops: enclosingLoops,
          branchPath: literal ? enclosingPath
            : [...enclosingPath, id + ":else"] });
      mergeVars(thenSnap, snapshotVars());
      return;
    }
    if (["while", "do", "for", "foreach"].includes(n.kind)) {
      const loopDead = n.test?.kind === "boolean" && !n.test.value;
      if (n.test) visitExpr(n.test, depth, dead);
      if (n.source) visitExpr(n.source, depth, dead);
      if (n.init) visitStmt(n.init, depth, dead);
      const pre = snapshotVars();
      if (n.kind === "foreach") {
        invalidate(rootVar(n.value));
        invalidate(rootVar(n.key));
      }
      const id = `loop${seq}`;
      branchStack.push(id + ":body");
      loopStack.push(id);
      visitStmt(n.body, depth + 1, dead || loopDead);
      loopStack.pop();
      branchStack.pop();
      if (n.increment) visitStmt(n.increment, depth, dead);
      mergeVars(pre, snapshotVars());
      return;
    }
    if (n.kind === "switch") {
      visitExpr(n.test, depth, dead);
      const id = `switch${seq}`;
      const pre = snapshotVars();
      let joined = pre;
      (n.body?.children || []).forEach((c, i) => {
        restoreVars({
          vars: cloneMap(pre.vars), prepared: cloneMap(pre.prepared),
          varClasses: cloneMap(pre.varClasses),
          aliases: cloneMap(pre.aliases),
          versions: new Map(pre.versions),
          objVersions: new Map(pre.objVersions),
          refGroups: cloneMap(pre.refGroups),
          objCanon: new Map(pre.objCanon), epoch: pre.epoch,
        });
        branchStack.push(`${id}:case${i}`);
        visitStmt(c.body, depth + 1, dead);
        branchStack.pop();
        const caseSnap = snapshotVars();
        restoreVars(joined);
        mergeVars(joined, caseSnap);
        joined = snapshotVars();
      });
      restoreVars(joined);
      return;
    }
    if (n.kind === "try") {
      const id = `try${seq}`;
      const pre = snapshotVars();
      branchStack.push(id + ":try");
      visitStmt(n.body, depth, dead);
      branchStack.pop();
      const trySnap = snapshotVars();
      restoreVars(pre);
      let joined = trySnap;
      (n.catches || []).forEach((c, i) => {
        restoreVars({
          vars: cloneMap(pre.vars), prepared: cloneMap(pre.prepared),
          varClasses: cloneMap(pre.varClasses),
          aliases: cloneMap(pre.aliases),
          versions: new Map(pre.versions),
          objVersions: new Map(pre.objVersions),
          refGroups: cloneMap(pre.refGroups),
          objCanon: new Map(pre.objCanon), epoch: pre.epoch,
        });
        if (c.variable?.name) invalidate(c.variable.name);
        branchStack.push(`${id}:catch${i}`);
        visitStmt(c.body, depth + 1, dead);
        branchStack.pop();
        const catchSnap = snapshotVars();
        restoreVars(joined);
        mergeVars(joined, catchSnap);
        joined = snapshotVars();
      });
      restoreVars(joined);
      if (n.always) visitStmt(n.always, depth, dead);
      return;
    }
    visitExpr(n, depth, dead);
  };
  visitStmt(fn.body, 0, false);
  return { events, guards, aliases: proofSnap(), branchExits, hasGoto };
}
function moneyEventsJs(fn, seen = new Set()) {
  const events = [], guards = [];
  let vars = new Map(), prepared = new Map(), varClasses = new Map();
  let aliases = new Map(), versions = new Map(), objVersions = new Map();
  let objCanon = new Map();
  let containerMembers = new Map();
  const canon = (name) => objCanon.get(name) || name;
  let epoch = 0, counter = 0, seq = 0;
  const branchStack = [], loopStack = [];
  const branchExits = new Map();
  let hasGoto = false;
  const tokenOf = (name) => `${name}@${epoch}:${versions.get(name) ?? 0}`;
  const affectedOf = (obj) =>
    `affected:${canon(obj)}@${epoch}:${objVersions.get(canon(obj)) ?? 0}`;
  const proofSnap = () => ({
    aliases: new Map([...aliases].map(([k, v]) => [k, new Set(v)])),
    versions: new Map(versions), objVersions: new Map(objVersions),
    objCanon: new Map(objCanon), epoch,
  });
  const invalidate = (name) => {
    if (name && typeof name === "string") versions.set(name, ++counter);
    else epoch++;
  };
  const invalidateObject = (name) => {
    if (!name) return;
    objVersions.set(canon(name), ++counter);
    for (const [k, v] of objCanon)
      if (v === canon(name)) versions.set(k, ++counter);
    versions.set(name, ++counter);
  };
  const cloneMap = (m) => new Map([...m].map(([k, v]) => [k, new Set(v)]));
  const snapshotVars = () => ({
    vars: cloneMap(vars), prepared: cloneMap(prepared),
    varClasses: cloneMap(varClasses), aliases: cloneMap(aliases),
    versions: new Map(versions), objVersions: new Map(objVersions),
    objCanon: new Map(objCanon),
    containerMembers: cloneMap(containerMembers), epoch,
  });
  const restoreVars = (snap) => {
    vars = snap.vars; prepared = snap.prepared;
    varClasses = snap.varClasses || new Map();
    aliases = snap.aliases || new Map();
    versions = snap.versions || new Map();
    objVersions = snap.objVersions || new Map();
    objCanon = snap.objCanon || new Map();
    containerMembers = snap.containerMembers || new Map();
    epoch = snap.epoch || 0;
  };
  const freshCopy = (snap) => ({
    vars: cloneMap(snap.vars), prepared: cloneMap(snap.prepared),
    varClasses: cloneMap(snap.varClasses),
    aliases: cloneMap(snap.aliases),
    versions: new Map(snap.versions),
    objVersions: new Map(snap.objVersions),
    objCanon: new Map(snap.objCanon),
    containerMembers: cloneMap(snap.containerMembers),
    epoch: snap.epoch,
  });
  const mergeVars = (a, b) => {
    const merge = (x, y) => {
      const out = new Map(x);
      for (const [k, v] of y) out.set(k, union(out.get(k) || [], v));
      return out;
    };
    vars = merge(a.vars, b.vars);
    prepared = merge(a.prepared, b.prepared);
    varClasses = merge(a.varClasses || new Map(), b.varClasses || new Map());
    aliases = new Map();
    for (const [k, v] of a.aliases || []) {
      const w = (b.aliases || new Map()).get(k);
      if (w && v.size === w.size && [...v].every((t) => w.has(t)))
        aliases.set(k, new Set(v));
    }
    const mergeVersions = (x, y) => {
      const out = new Map();
      for (const k of new Set([...x.keys(), ...y.keys()]))
        out.set(k, x.get(k) === y.get(k) ? x.get(k) : ++counter);
      return out;
    };
    versions = mergeVersions(a.versions || new Map(),
                             b.versions || new Map());
    objVersions = mergeVersions(a.objVersions || new Map(),
                                b.objVersions || new Map());
    epoch = a.epoch === b.epoch ? a.epoch : ++counter;
    objCanon = new Map();
    for (const k of new Set([...(a.objCanon || new Map()).keys(),
                             ...(b.objCanon || new Map()).keys()]))
      objCanon.set(k, a.objCanon?.get(k) === b.objCanon?.get(k)
        ? a.objCanon.get(k) : k + "\0unknown" + (++counter));
    containerMembers = merge(a.containerMembers || new Map(),
                             b.containerMembers || new Map());
  };
  const pushSql = (sqls, depth, dead, resultVar, objectVar, node = null) => {
    // Executing a statement sets affected rows to a fresh
    // version; the event token is that version, and any
    // later statement bumps it again.
    if (objectVar && sqls.size)
      objVersions.set(canon(objectVar), ++counter);
    for (const sql of sqls)
      events.push({ sql, depth, dead, seq: seq++, resultVar, objectVar, node,
        path: [...branchStack], loops: [...loopStack],
        resultToken: resultVar ? tokenOf(resultVar) : null,
        affectedToken: objectVar ? affectedOf(objectVar) : null,
        claim: isClaimSql(sql), money: isMoneySql(sql),
        tx: isTxSql(sql), commit: isCommitSql(sql),
        rollback: isRollbackSql(sql) });
  };
  const rootVar = (n) => {
    while (n?.type === "MemberExpression") n = n.object;
    return n?.type === "Identifier" ? n.name : null;
  };
  const versionedTokens = (n) => new Set(
    [...guardTokensJs(n)].map((t) => t.startsWith("affected:")
      ? affectedOf(t.slice(9)) : tokenOf(t)));
  const positiveTokens = (n) => {
    if (!n) return null;
    if (["Identifier", "MemberExpression"].includes(n.type))
      return versionedTokens(n);
    if (n.type === "UnaryExpression" && n.operator === "!") {
      const inner = n.argument;
      if (inner?.type === "BinaryExpression" &&
          ["!==", "!=", "===", "=="].includes(inner.operator)) {
        const lit = (x) => x?.type === "Literal" ? x.value : null;
        const neg = (["!==", "!="].includes(inner.operator) &&
                     [lit(inner.left), lit(inner.right)]
                       .some((v) => v === 1 || v === true)) ||
          (["===", "=="].includes(inner.operator) &&
           [lit(inner.left), lit(inner.right)]
             .some((v) => v === 0 || v === false));
        if (neg) return versionedTokens(inner);
      }
      return null;
    }
    if (n.type === "LogicalExpression" && n.operator === "&&") {
      const a = positiveTokens(n.left), b = positiveTokens(n.right);
      if (!a && !b) return null;
      return union(a || [], b || []);
    }
    if (n.type === "BinaryExpression" &&
        ["===", "==", ">=", ">", "!==", "!="].includes(n.operator)) {
      const lit = (x) => x?.type === "Literal" ? x.value : null;
      const vals = [lit(n.left), lit(n.right)];
      const positive =
        (["===", "=="].includes(n.operator) &&
         vals.some((v) => v === 1 || v === true)) ||
        (n.operator === ">=" && vals.includes(1)) ||
        (n.operator === ">" && vals.includes(0)) ||
        (["!==", "!="].includes(n.operator) &&
         vals.some((v) => v === 0 || v === false));
      return positive ? versionedTokens(n) : null;
    }
    return null;
  };
  const recordContainerMembers = (name, node) => {
    const members = new Set();
    const collect = (x) => {
      if (!x) return;
      if (x.type === "Identifier") members.add(canon(x.name));
      if (x.type === "ArrayExpression") x.elements.forEach(collect);
      if (x.type === "ObjectExpression")
        x.properties.forEach((pr) => collect(pr.value));
    };
    collect(node);
    if (members.size) containerMembers.set(name, members);
    else containerMembers.delete(name);
  };
  const boundNames = (pattern, out = new Set()) => {
    if (!pattern || typeof pattern.type !== "string") return out;
    if (pattern.type === "Identifier") out.add(pattern.name);
    for (const v of Object.values(pattern)) {
      if (Array.isArray(v)) v.forEach((c) => boundNames(c, out));
      else if (v && typeof v === "object" && v.type) boundNames(v, out);
    }
    return out;
  };
  // A nested closure that assigns a captured name can
  // overwrite the proof whenever it runs: invalidate at
  // the point the closure is created.
  const invalidateClosureWrites = (n) => {
    const walk = (x) => {
      if (!x || typeof x.type !== "string") return;
      if (x.type === "AssignmentExpression")
        for (const name of boundNames(x.left)) invalidate(name);
      if (x.type === "UpdateExpression") invalidate(rootVar(x.argument));
      for (const v of Object.values(x)) {
        if (Array.isArray(v)) v.forEach(walk);
        else if (v && typeof v === "object" && v.type) walk(v);
      }
    };
    walk(n.body);
  };
  const visit = (n, depth, dead, resultVar = null) => {
    if (!n || typeof n.type !== "string") return;
    if (["FunctionDeclaration", "FunctionExpression",
         "ArrowFunctionExpression"].includes(n.type) && n !== fn.node) {
      invalidateClosureWrites(n);
      return;
    }
    if (n.type === "IfStatement") {
      const testStart = seq;
      const enclosingPath = [...branchStack];
      const enclosingLoops = [...loopStack];
      visit(n.test, depth, dead);
      const tokens = guardTokensJs(n.test);
      for (const e of events)
        if (e.claim && e.seq >= testStart && !e.resultVar) {
          e.resultVar = "\0guardcall" + testStart;
          e.resultToken = e.resultVar;
          tokens.add(e.resultVar);
        }
      const proof = proofSnap();
      const testDead = n.test?.type === "Literal" && !n.test.value;
      const elseDead = n.test?.type === "Literal" && !!n.test.value;
      const literal = testDead || elseDead;
      const id = `if${testStart}`;
      if (!literal && n.alternate)
        branchExits.set(id, { then: n.consequent,
                              else: n.alternate, lang: "js" });
      const bodyDepth = elseDead ? depth : depth + 1;
      const elseDepth = testDead ? depth : depth + 1;
      const pre = snapshotVars();
      const startSeq = seq;
      if (!literal) branchStack.push(id + ":then");
      visit(n.consequent, bodyDepth, dead || testDead);
      if (!literal) branchStack.pop();
      if (tokens.size)
        guards.push({ test: n.test, lang: "js", negated: false, tokens,
          depth, seq: startSeq, endSeq: seq, branch: n.consequent,
          scopeFn: fn, proof, path: enclosingPath,
          loops: enclosingLoops,
          branchPath: literal ? enclosingPath
            : [...enclosingPath, id + ":then"] });
      const thenSnap = snapshotVars();
      restoreVars(pre);
      const elseStart = seq;
      if (n.alternate) {
        if (!literal) branchStack.push(id + ":else");
        visit(n.alternate, elseDepth, dead || elseDead);
        if (!literal) branchStack.pop();
      }
      if (n.alternate && tokens.size)
        guards.push({ test: n.test, lang: "js", negated: true, tokens,
          depth, seq: elseStart, endSeq: seq, branch: n.alternate,
          scopeFn: fn, proof, path: enclosingPath,
          loops: enclosingLoops,
          branchPath: literal ? enclosingPath
            : [...enclosingPath, id + ":else"] });
      mergeVars(thenSnap, snapshotVars());
      return;
    }
    if (["ForStatement", "ForOfStatement", "ForInStatement",
         "WhileStatement", "DoWhileStatement"].includes(n.type)) {
      const pre = snapshotVars();
      visit(n.init || n.left, depth, dead);
      visit(n.test, depth, dead);
      const id = `loop${seq}`;
      branchStack.push(id + ":body");
      loopStack.push(id);
      visit(n.body, depth + 1, dead);
      loopStack.pop();
      branchStack.pop();
      visit(n.update, depth, dead);
      mergeVars(pre, snapshotVars());
      return;
    }
    if (n.type === "TryStatement") {
      const id = `try${seq}`;
      const pre = snapshotVars();
      branchStack.push(id + ":try");
      visit(n.block, depth, dead);
      branchStack.pop();
      const trySnap = snapshotVars();
      restoreVars(pre);
      let joined = trySnap;
      if (n.handler) {
        restoreVars(freshCopy(pre));
        for (const name of boundNames(n.handler.param)) invalidate(name);
        branchStack.push(id + ":catch");
        visit(n.handler.body, depth + 1, dead);
        branchStack.pop();
        const catchSnap = snapshotVars();
        restoreVars(joined);
        mergeVars(joined, catchSnap);
        joined = snapshotVars();
      }
      restoreVars(joined);
      if (n.finalizer) visit(n.finalizer, depth, dead);
      return;
    }
    if (n.type === "SwitchStatement") {
      visit(n.discriminant, depth, dead);
      const id = `switch${seq}`;
      const pre = snapshotVars();
      let joined = pre;
      n.cases.forEach((c, i) => {
        restoreVars(freshCopy(pre));
        branchStack.push(`${id}:case${i}`);
        c.consequent.forEach((stmt) => visit(stmt, depth + 1, dead));
        branchStack.pop();
        const caseSnap = snapshotVars();
        restoreVars(joined);
        mergeVars(joined, caseSnap);
        joined = snapshotVars();
      });
      restoreVars(joined);
      return;
    }
    if (n.type === "ConditionalExpression") {
      visit(n.test, depth, dead);
      const id = `tern${seq}`;
      const pre = snapshotVars();
      branchStack.push(id + ":then");
      visit(n.consequent, depth + 1, dead, resultVar);
      branchStack.pop();
      const thenSnap = snapshotVars();
      restoreVars(pre);
      branchStack.push(id + ":else");
      visit(n.alternate, depth + 1, dead, resultVar);
      branchStack.pop();
      mergeVars(thenSnap, snapshotVars());
      return;
    }
    if (n.type === "LogicalExpression") {
      visit(n.left, depth, dead);
      const pre = snapshotVars();
      branchStack.push(`sc${seq}:${n.operator}`);
      visit(n.right, depth + 1, dead, resultVar);
      branchStack.pop();
      mergeVars(pre, snapshotVars());
      return;
    }
    if (n.type === "VariableDeclarator") {
      if (n.id?.type === "Identifier") {
        const sqls = sqlStringsJs(n.init, vars);
        if (sqls.size) vars.set(n.id.name, sqls);
        if (n.init?.type === "CallExpression" &&
            jsPropName(n.init.callee) === "prepare")
          prepared.set(n.id.name, sqlStringsJs(n.init.arguments?.[0], vars));
        const tokens = positiveTokens(n.init);
        if (n.init?.type === "Identifier")
          objCanon.set(n.id.name, canon(n.init.name));
        else objCanon.delete(n.id.name);
        recordContainerMembers(n.id.name, n.init);
        invalidate(n.id.name);
        if (tokens?.size) aliases.set(tokenOf(n.id.name), tokens);
        if (n.init?.type === "NewExpression" && n.init.callee?.name)
          varClasses.set(n.id.name, new Set([n.init.callee.name]));
        else if (n.init?.type === "Identifier" &&
                 varClasses.has(n.init.name))
          varClasses.set(n.id.name, new Set(varClasses.get(n.init.name)));
        visit(n.init, depth, dead, n.id.name);
      } else {
        visit(n.init, depth, dead);
        for (const name of boundNames(n.id)) invalidate(name);
      }
      return;
    }
    if (n.type === "AssignmentExpression") {
      if (n.left?.type === "Identifier" && n.operator === "=") {
        const sqls = sqlStringsJs(n.right, vars);
        if (sqls.size) vars.set(n.left.name, sqls);
        else vars.delete(n.left.name);
        if (n.right?.type === "CallExpression" &&
            jsPropName(n.right.callee) === "prepare")
          prepared.set(n.left.name,
            sqlStringsJs(n.right.arguments?.[0], vars));
        const tokens = positiveTokens(n.right);
        if (n.right?.type === "Identifier")
          objCanon.set(n.left.name, canon(n.right.name));
        else objCanon.delete(n.left.name);
        recordContainerMembers(n.left.name, n.right);
        invalidate(n.left.name);
        if (tokens?.size) aliases.set(tokenOf(n.left.name), tokens);
        if (n.right?.type === "NewExpression" && n.right.callee?.name)
          varClasses.set(n.left.name, new Set([n.right.callee.name]));
        else if (n.right?.type === "Identifier" &&
                 varClasses.has(n.right.name))
          varClasses.set(n.left.name,
            new Set(varClasses.get(n.right.name)));
        else varClasses.delete(n.left.name);
        visit(n.right, depth, dead, n.left.name);
      } else {
        if (n.left?.type === "Identifier" && n.operator === "+=") {
          const prev = vars.get(n.left.name) || new Set([" ? "]);
          const add = sqlStringsJs(n.right, vars);
          const out = new Set();
          for (const x of prev)
            for (const y of add.size ? add : [" ? "]) out.add(x + y);
          vars.set(n.left.name, capSqlSet(out));
        } else if (n.left?.type === "Identifier") {
          vars.delete(n.left.name);
          prepared.delete(n.left.name);
        }
        visit(n.right, depth, dead);
        const root = rootVar(n.left);
        if (root) {
          invalidate(root);
          invalidateObject(root);
          // a[0].affectedRows = 1 writes the held object.
          for (const member of containerMembers.get(root) || [])
            invalidateObject(member);
        }
        for (const name of boundNames(n.left)) invalidate(name);
        if (n.left?.type === "MemberExpression")
          visit(n.left.object, depth, dead);
      }
      return;
    }
    if (n.type === "UpdateExpression") {
      visit(n.argument, depth, dead);
      invalidate(rootVar(n.argument));
      return;
    }
    if (n.type === "UnaryExpression" && n.operator === "delete") {
      const root = rootVar(n.argument);
      if (root) { invalidate(root); objVersions.set(root, ++counter); }
      return;
    }
    if (n.type === "CallExpression") {
      const prop = n.callee?.type === "MemberExpression"
        ? jsPropName(n.callee) : null;
      const objectVar = n.callee?.object?.type === "Identifier"
        ? n.callee.object.name : null;
      if (n.callee?.type === "Identifier" && n.callee.name === "eval")
        epoch++;
      // Container mutation: Object.assign(target, ...),
      // target.push(...) and friends overwrite held proof.
      if (["assign", "defineProperty", "set"].includes(prop) &&
          n.arguments?.[0]?.type === "Identifier" &&
          ["Object", "Reflect"].includes(n.callee?.object?.name)) {
        invalidate(n.arguments[0].name);
        invalidateObject(n.arguments[0].name);
      }
      if (["push", "splice", "fill", "copyWithin"].includes(prop) &&
          objectVar) {
        invalidate(objectVar);
        invalidateObject(objectVar);
        const members = containerMembers.get(objectVar) || new Set();
        for (const a of n.arguments || [])
          if (a?.type === "Identifier") members.add(canon(a.name));
        if (members.size) containerMembers.set(objectVar, members);
      }
      if (["query", "exec", "execute", "run", "all", "get"].includes(prop) &&
          n.arguments?.length)
        pushSql(sqlStringsJs(n.arguments[0], vars), depth, dead,
          resultVar, objectVar, n);
      if (["run", "execute", "all", "get"].includes(prop) &&
          objectVar && prepared.has(objectVar) &&
          !sqlStringsJs(n.arguments?.[0], vars).size)
        pushSql(prepared.get(objectVar), depth, dead, resultVar, objectVar, n);
      const info = claimHelperInfo(
        helperKeysForCall(fn, n, varClasses), seen);
      if (info)
        events.push({ sql: "INSERT idempotency claim (helper)", depth, dead,
          seq: seq++, resultVar, objectVar, node: n, claim: true,
          path: [...branchStack], loops: [...loopStack],
          resultToken: resultVar ? tokenOf(resultVar) : null,
          affectedToken: null,
          money: false,
          tx: false, commit: false, rollback: false,
          helperExits: info.exitsOnFail,
          helperReturns: info.returnsGuard });
      n.arguments.forEach((a) => visit(a, depth, dead));
      if (n.callee?.object) visit(n.callee.object, depth, dead);
      // Unknown calls can write object properties of their
      // arguments: invalidate argument proof identity.
      const exempt = ["query", "exec", "execute", "run", "all",
        "get", "prepare"].includes(prop) ||
        n.callee?.object?.name === "console" ||
        ["stringify", "parse"].includes(prop);
      if (!exempt)
        for (const a of n.arguments || []) {
          const root = rootVar(a);
          if (root) { invalidate(root); invalidateObject(root); }
        }
      return;
    }
    for (const v of Object.values(n)) {
      if (Array.isArray(v)) v.forEach((c) => { if (c?.type) visit(c, depth, dead); });
      else if (v && typeof v === "object" && v.type) visit(v, depth, dead);
    }
  };
  visit(fn.body, 0, false);
  return { events, guards, aliases: proofSnap(), branchExits, hasGoto };
}
function moneyFunctionCheck(key, fn) {
  // Every money function in the tree is judged in every run,
  // changed list or not. The changed list only adds money-path
  // and unscanned checks; it never suppresses a finding.
  // Dominance is path-sensitive, not order-sensitive: a claim
  // waives a money update only if the claim's branch path is
  // a prefix of the update's (the claim runs on every path
  // that reaches the update), every loop enclosing the update
  // also encloses the claim (a claim before a loop does not
  // gate money that repeats inside it), and the guard that
  // checks the claim likewise dominates the update or the
  // update sits inside the branch the guard proves won.
  const { events, guards, branchExits, hasGoto } = fn.lang === "php"
    ? moneyEventsPhp(fn) : moneyEventsJs(fn);
  const isPrefix = (a, b) => (a || []).length <= (b || []).length &&
    (a || []).every((x, i) => x === b[i]);
  // Path dominance allowing one join where the sibling branch
  // definitely exits (else-return): claim in the surviving
  // branch dominates money after the if.
  const dominates = (a, b) => {
    if (isPrefix(a, b)) return true;
    if ((a || []).length !== (b || []).length + 1) return false;
    if (!isPrefix(b, a)) return false;
    const last = a[a.length - 1];
    const [id, side] = [last.slice(0, last.lastIndexOf(":")),
                        last.slice(last.lastIndexOf(":") + 1)];
    const branches = branchExits?.get(id);
    if (!branches) return false;
    if (!("exited" in branches)) {
      const shallow = branches.lang === "php"
        ? shallowExitPhp : shallowExitJs;
      branches.exited = shallow(branches.else) ? "else"
        : shallow(branches.then) ? "then" : null;
    }
    return !!branches.exited && branches.exited !== side;
  };
  const claimDominates = (claim, ev) =>
    dominates(claim.path, ev.path) &&
    (ev.loops || []).every((l) => (claim.loops || []).includes(l));
  for (const ev of events) {
    if (!ev.money || ev.dead) continue;
    if (isAtomicSql(ev.sql)) continue;
    if (hasGoto) {
      report(fn.file, line(fn.node), "non-idempotent-money",
        `${key.split(/[:]/).pop()}() executes a money UPDATE in a function using goto/label, so no claim or guard dominance can be proven (fail closed)`);
      continue;
    }
    let waived = false;
    for (const claim of events) {
      if (!claim.claim || claim.dead) continue;
      // Pattern A: dominating claim before the update, gated by
      // an affected-rows check (or a helper that exits on duplicate).
      if (claim.seq < ev.seq && claimDominates(claim, ev)) {
        if (claim.helperExits) waived = true;
        for (const g of guards) {
          if (g.seq <= claim.seq) continue;
          const p = guardBranchPolarity(g, claim);
          const exitKind = p.failed ? guardExits(g) : null;
          // A break/continue guard only skips the rest of the
          // same loop iteration: it waives money in that same
          // loop, never money after the loop.
          const definiteExit = exitKind === "exit" ||
            (exitKind === "loop" &&
             (g.loops || []).length === (ev.loops || []).length &&
             (g.loops || []).every((l) => (ev.loops || []).includes(l)));
          if (p.failed && definiteExit &&
              g.endSeq <= ev.seq && dominates(g.path, ev.path))
            waived = true;
          if (p.won && ev.seq >= g.seq && ev.seq < g.endSeq &&
              isPrefix(g.branchPath, ev.path))
            waived = true;
        }
      }
      // Pattern B: same-transaction claim after the update with
      // an affected-rows rollback guard before COMMIT. The
      // transaction must dominate the update, and every COMMIT
      // after the claim must be dominated by a guard whose
      // failed branch rolls back or exits and whose proof
      // token is version-linked to this claim (directly or
      // through an unmodified alias such as
      // $writes_ok = 1 === $claimed). Reaching a commit then
      // proves the claim won on that path; a commit on a path
      // that skipped the claim, or a guard inside a sibling
      // branch, never waives.
      if (claim.seq > ev.seq) {
        const tx = events.some((e) => e.tx && !e.dead &&
          e.seq < ev.seq && dominates(e.path, ev.path));
        const commits = events.filter((e) => e.commit && !e.dead &&
          e.seq > claim.seq);
        const guard = guards.find((g) =>
          g.seq > claim.seq &&
          guardBranchPolarity(g, claim).failed &&
          (guardRollsBack(g) || guardExits(g) === "exit") &&
          commits.length &&
          commits.every((c) => dominates(g.path, c.path)));
        if (tx && guard) waived = true;
      }
      if (waived) break;
    }
    if (!waived)
      report(fn.file, line(fn.node), "non-idempotent-money",
        `${key.split(/[:]/).pop()}() executes a money UPDATE with no dominating executed idempotency claim gating it (affected-rows guard or same-transaction claim with rollback)`);
  }
}

// ---------- summaries to actual convergence ----------
const phpHasGoto = (n) => {
  let found = false;
  const walk = (x) => {
    if (!x || typeof x !== "object" || found) return;
    if (x.kind === "goto" || x.kind === "label") { found = true; return; }
    if (["function", "class", "method", "closure", "arrowfunc"]
        .includes(x.kind) && x !== n) return;
    for (const v of Object.values(x)) {
      if (Array.isArray(v)) v.forEach(walk);
      else if (v && typeof v === "object") walk(v);
    }
  };
  walk(n);
  return found;
};
function analyseFunction(key, fn, summary) {
  const ctx = newCtx(fn.file, fn.lang);
  ctx.summary = summary;
  ctx.fnKey = key;
  ctx.namespace = fn.namespace || "";
  ctx.className = fn.className || null;
  ctx.paramNames = fn.params;
  ctx.hasGoto = fn.lang === "php" && phpHasGoto(fn.body);
  if (fn.captures) for (const [k, v] of fn.captures) ctx.env.set(k, v);
  fn.params.forEach((p, i) => {
    if (p) {
      const label = "p@" + key + "@" + i;
      ctx.ownLabels.set(label, i);
      ctx.env.set(p, isSensitiveName(p)
        ? union(taintForName(p), [label]) : new Set([label]));
    }
  });
  if (fn.lang === "php") phpStmt(ctx, fn.body);
  else if (fn.body) jsStmt(ctx, fn.body);
  summary.returns = union(summary.returns, ctx.returns);
  for (const k of ctx.returnCb) summary.returnCb.add(k);
  for (const [k, v] of ctx.returnKeyCb)
    summary.returnKeyCb.set(k,
      union(summary.returnKeyCb.get(k) || [], v));
}
const summaryState = () => JSON.stringify([...summaries.entries()].sort()
  .map(([k, s]) => [k, [...s.returns].sort(), [...s.sinkParams].sort(),
    [...s.sinkLabels].sort(), [...s.returnCb].sort(),
    s.sinkSource, [...s.outParams.entries()].map(([i, t]) => [i, [...t].sort()]),
    [...(s.returnKeyCb || [])].map(([k, v]) => [k, [...v].sort()])]));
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
    ctx.hasGoto = lang === "php" && phpHasGoto(ast);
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
  if (s.sinkLabels.size && !fnCalled &&
      [...s.sinkLabels].some((t) => t.startsWith("dyn@")))
    report(s.sinkAt?.file || fns[0].file, s.sinkAt?.line || line(fns[0].node),
      "secrecy-leak",
      "dynamic-key getter value reaches a sink in a function with no dominating admin capability guard and no guarded call site");
}
// Top-level money updates are judged too, not only functions.
for (const { file, lang, ast } of parsed)
  moneyFunctionCheck(file + ":top-level",
    { file, lang, body: ast, node: ast });
// Money-path and gate-dependency changes need policy approval
// (reviewer + security PASS on exact head). Existing forbidden-path
// behaviour in sabotage_suite.py is untouched.
if (changed && !policyApproved && !skipMoneyPath)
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
