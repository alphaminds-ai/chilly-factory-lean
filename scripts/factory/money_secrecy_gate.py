#!/usr/bin/env python3
"""Story 140: risk-tiered supplier-secrecy and money-safety CI gate.

Not a plain text search. The gate (1) classifies a change as high
risk from its paths and content, (2) tokenises and parses PHP/JS
into an AST and tracks taint from sensitive sources (raw supplier
cost, supplier keys, activation secrets, personal data) through
assignments anywhere in an expression, containers, string
interpolation and function summaries, and (3) fails when a
tainted value or a sensitive field reaches a sink: a public
response, a language-model tool, a log line, or a partner/customer
screen. High-risk pull requests additionally require the
policy-approved label, which the factory only applies after green
checks plus independent reviewer and security PASS on the exact
head, so high-risk work cannot auto-merge without those verdicts.

Neutral-name residual (repair 12): this gate keys on named signals.
A secret renamed to a neutral field carries no signal and can pass,
for example $r['amount'] decoded from JSON, and a money operation
named settle(), transfer_funds() or grant_points() can classify
standard.  PASS is therefore not proof against renamed fields or
operations; independent reviewer and security review on the exact
head remain the control for that residual.  The same honesty applies
to fully dynamic dispatch/include targets with no literal name.

Rollback dispatch (base == head, or --full-tree) scans the whole
deployable wp-content tree.  Legitimate pre-existing uses are
allowlisted only there, by exact path, sink, normalised sink-line
hash and occurrence count, each with a documented reason below; a
new, duplicated or edited leaking line is not allowlisted and
fails.  The allowlist never applies to a pull-request diff.

Unknown is never PASS: an unreadable diff or file fails closed.
"""
from __future__ import annotations

import argparse
import re
import subprocess
import sys
from pathlib import Path

# --- Risk tiers -------------------------------------------------------
HIGH_RISK_WORDS = (
    "schema", "migration", "payout", "refund", "supplier", "wallet",
    "ledger", "checkout", "provisioning", "payment", "pricing",
    "credential", "secret", "activation", "billing", "money",
    "balance", "topup", "top-up", "invoice", "coupon", "api-keys",
    "api_keys", "api-key", "api_key", "apikey", "transactions",
    "credits",
)
# Whole path segments (so author.php is not auth, prices.php is price).
HIGH_RISK_SEGMENTS = {
    "billing", "money", "balance", "credit", "credits", "topup",
    "invoice", "invoices", "coupon", "coupons", "price", "prices",
    "rate", "rates", "auth", "order", "orders", "transaction",
    "transactions", "charge", "charges", "debit", "payout", "refund",
    "wallet", "ledger", "payment", "payments", "checkout",
}
HIGH_RISK_PATHS = (".github/workflows/", "scripts/factory/", "policy/",
                   "AGENTS.md")
# Content that makes any file high risk even if its path looks tame.
HIGH_RISK_CONTENT = re.compile(
    r"CREATE\s+TABLE|ALTER\s+TABLE|dbDelta|register_rest_route|wp_ajax_"
    r"|->\s*(charges|payouts|refunds)\b|\bprovision\w*\s*\("
    r"|\b(wallet|ledger|refund|payout|pay_out|process_refund|supplier|provision)\w*\s*\("
    r"|\b\w*(?:debit|credit|charge|refund|payout|pay_out|top_?up|invoice"
    r"|billing|balance|wallet|ledger|payment|checkout|provision|supplier"
    r"|api_?key|auth)\w*\s*\("
    r"|update_(user|post)_meta\s*\([^)]*"
    r"(balance|wallet|ledger|supplier|cost)"
    # Direct SQL that mutates a balance/wallet/ledger, including the
    # usermeta form meta_key='balance', is money movement even in a
    # tame path with no money-named function.
    r"|\b(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM|REPLACE\s+INTO)\b"
    r"[^;]{0,300}?\b(?:balance|wallet|ledger)\w*\b"
    r"|meta_key\s*=\s*['\"][^'\"]*(?:balance|wallet|ledger)"
    r"|\b(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM)\b[^;]{0,200}?"
    r"(?:usermeta|postmeta)[^;]{0,200}?"
    r"(?:balance|wallet|ledger|supplier_cost)", re.I)


def classify(paths, diff_text=""):
    """Return (tier, reasons). Tier is 'high' or 'standard'."""
    reasons = []
    for p in paths:
        low = p.lower()
        if any(p == h or p.startswith(h) for h in HIGH_RISK_PATHS):
            reasons.append(f"high-path:{p}")
        elif any(w in low for w in HIGH_RISK_WORDS) or (
                set(re.split(r"[^a-z0-9]+", low)) & HIGH_RISK_SEGMENTS):
            reasons.append(f"high-path-word:{p}")
    if diff_text and HIGH_RISK_CONTENT.search(diff_text):
        reasons.append("high-content")
    return ("high" if reasons else "standard"), reasons


# --- Sensitive sources ------------------------------------------------
# Identifiers only (variable, array key, property, meta key, constant),
# never prose: a warning sentence naming ICCID is not a leak.
_SENSITIVE_NAME = (
    r"(?:wholesale\w*|(?:supplier|vendor|provider)[_\-]?"
    r"(?:cost|price|key|secret|token)"
    r"|cost[_\-]?price|buy[_\-]?price|purchase[_\-]?price"
    r"|raw[_\-]?cost|unit[_\-]?cost"
    r"|api[_\-]?key|secret[_\-]?key|private[_\-]?key|client[_\-]?secret"
    r"|access[_\-]?(?:code|token)|auth[_\-]?token|bearer[_\-]?token"
    r"|activation[_\-]?(?:code|secret)|lpa(?:[_\-]?code|string)?"
    r"|iccid|qr[_\-]?(?:code|payload)|smdp\w*"
    r"|customer[_\-]?(?:email|phone|name|address)"
    r"|user[_\-]?(?:email|phone)|billing[_\-]?(?:email|phone|address)"
    r"|passport\w*|date[_\-]?of[_\-]?birth|personal[_\-]?data"
    r"|secret|token|password|credential\w*|margin|activation[_\-]?link"
    r"|(?:supplier|vendor|provider|partner|reseller|net|trade|buy|unit)"
    r"[_\-]?(?:cost|price|rate|margin)|webhook[_\-]?secret|api[_\-]?secret"
    r"|refresh[_\-]?token|session[_\-]?token|auth[_\-]?key|signing[_\-]?key"
    r"|encryption[_\-]?key|esim[_\-]?code|full[_\-]?name|card[_\-]?number"
    r"|bank[_\-]?account|national[_\-]?id|email|phone|address"
    r"|authorization|http[_\-]?authorization"
    r"|php[_\-]?auth\w*|http[_\-]?cookie|session[_\-]?id"
    r"|(?:^|[_\-])(?:eid|imsi|msisdn|dob|iban|otp|ssn)(?:$|[_\-]))"
)
SENSITIVE_IDENT = re.compile(
    r"(?:\$" + _SENSITIVE_NAME + r"\b"
    r"|\[\s*['\"]_?\w*" + _SENSITIVE_NAME + r"\w*['\"]\s*\]"
    r"|['\"]_?\w*" + _SENSITIVE_NAME + r"\w*['\"]\s*=>"
    r"|(?:->|\.)\s*" + _SENSITIVE_NAME + r"\b"
    r"|\b(?:ESIMACCESS|SUPPLIER|PROVIDER)_\w*(?:KEY|SECRET|TOKEN)\b"
    r"|(?:->|\.)\s*(?:email|phone)\b|\[\s*['\"]cost['\"]\s*\]"
    r"|get_(?:post|user|order)_meta\s*\([^)]*['\"]_?\w*"
    + _SENSITIVE_NAME + r"\w*['\"])", re.I)

# --- Sinks -------------------------------------------------------------
SINKS = (
    ("public-response", re.compile(
        r"wp_send_json|rest_ensure_response|new\s+WP_REST_Response"
        r"|wp_ajax_|register_rest_route|json_encode\s*\(\s*\$|header\s*\("
        r"|\breturn\s+(?:array\s*\(|\[|\$)", re.I)),
    ("language-model-tool", re.compile(
        r"tool[_\-]?(?:definition|schema|result|call)|function[_\-]?call"
        r"|chat/completions|openai|anthropic|gemini"
        r"|system[_\-]?prompt|tool_choice", re.I)),
    ("log", re.compile(
        r"error_log\s*\(|->\s*(?:log|info|warning|error|debug)\s*\("
        r"|wc_get_logger|file_put_contents\s*\(|var_dump\s*\(|print_r\s*\("
        r"|\bdie\s*\(|\bexit\s*\(|throw\s+new|wp_mail\s*\(|setcookie\s*\("
        r"|update_option\s*\(|set_transient\s*\(|wp_remote_(?:post|get|request)\s*\("
        r"|curl_exec\s*\(|console\.(?:log|error|warn|info|debug)\s*\("
        r"|innerHTML|document\.(?:write|writeln)|insertAdjacentText"
        r"|replaceChildren|clipboard\.writeText|location\.assign"
        r"|fetch\s*\(", re.I)),
    ("screen", re.compile(
        r"\becho\b|\bprint\b|printf\s*\(|add_shortcode|<\?="
        r"|esc_html\s*\(|esc_attr\s*\(", re.I)),
)
# Path context upgrades a plain echo/return into a named sink.
PATH_SINKS = (
    ("screen", re.compile(r"templates?/|patterns?/|dashboard|shortcode"
                          r"|partner|customer|account", re.I)),
    ("public-response", re.compile(r"rest|ajax|api|endpoint", re.I)),
)
# Values proven safe at the sink: boolean presence, hash, redaction,
# masking, counts. Anything else carrying taint fails.
SAFE_WRAPPER = re.compile(
    r"(?:''\s*!==|!==\s*''|empty\s*\(|isset\s*\(|hash\s*\(|hash_hmac\s*\("
    r"|redact\w*\s*\(|mask\w*\s*\(|count\s*\(|strlen\s*\(|boolval\s*\()", re.I)

ASSIGN = re.compile(r"(\$[A-Za-z_]\w*)\s*(?:\.=|(?<![=!<>])=(?![=>]))\s*(.+?);?\s*$")
VAR = re.compile(r"\$[A-Za-z_]\w*")


def _strip_comment(line):
    s = line.strip()
    if s.startswith(("//", "#", "*", "/*")):
        return ""
    return line


def _sink_for(path, stmt):
    for name, pat in SINKS:
        if pat.search(stmt):
            # A bare return only counts in an API/tool/screen file;
            # a return in a pure domain class is not an exposure.
            if name == "public-response" and stmt.lstrip().startswith("return"):
                for pname, ppat in PATH_SINKS:
                    if ppat.search(path):
                        return pname
                continue
            return name
    for name, pat in PATH_SINKS:
        if pat.search(path) and re.search(r"\becho\b|return\s+(?:array|\[|\$)", stmt):
            return name
    return None



# --- Balanced parser / AST taint analysis (Story 140 repair) ----------
# The regex operand stripping used before repair 9 could not span
# balanced parentheses, masked a non-sensitive double-quoted literal
# to spaces (false-fail in comparisons), erased bareword array keys
# in string interpolation (leak), and stripped assignments hidden
# inside comparison operands (leak).  The gate therefore tokenises
# and parses PHP/JS into an AST and evaluates taint over the tree:
# comparisons and proven-safe wrappers yield a clean boolean/hash,
# but every sub-expression is still visited, so an assignment or a
# sink call nested inside an operand keeps its side effect.
_WHOLE_NAME = re.compile(
    r"(?:current_user|wc_order"
    r"|selected_(?:supplier|provider|plan|order|user|customer|product)s?"
    r"(?:_(?:data|details|response|payload|profile))?"
    r"|(?:supplier|provider|plan|order|user|customer|product)s?"
    r"(?:_(?:data|details|response|payload|profile|rows?|result|info))?"
    r"|\w+_(?:supplier|provider|plan|order|user|customer|product)s?"
    r"(?:_(?:data|details|response|payload|profile))?)", re.I)
_SENSITIVE_FULL = re.compile(
    r"_?\w*?(?:" + _SENSITIVE_NAME + r")\w*", re.I)
_CONST_SENSITIVE = re.compile(
    r"(?:ESIMACCESS|SUPPLIER|PROVIDER)_\w*(?:KEY|SECRET|TOKEN)", re.I)
_SUPERGLOBALS = {"$_GET", "$_POST", "$_REQUEST", "$_COOKIE", "$_FILES",
                 "$_SERVER", "$_SESSION", "$_ENV", "$GLOBALS"}
# Numeric conversion is NOT safe: intval($supplier_cost) still
# discloses the cost.  Only boolean/hash/redaction/count forms are.
_SAFE_CALLS = {"hash", "hash_hmac", "wp_hash", "redact", "mask", "count",
               "strlen", "boolval", "empty", "isset",
               "get_the_title", "get_the_id"}
_SAFE_METHODS = {"get_id", "get_name", "get_title", "get_price",
                 "get_regular_price", "get_sale_price", "get_total",
                 "get_subtotal", "get_status", "get_currency", "get_sku",
                 "get_slug", "get_type", "get_permalink", "get_date_created",
                 "get_date_modified", "get_stock_quantity", "get_stock_status"}
_META_GETTERS = {"get_post_meta", "get_user_meta", "get_order_meta",
                 "get_term_meta", "get_comment_meta"}
_OPTION_GETTERS = {"get_option", "get_transient", "get_site_option",
                   "get_user_option"}
_SINK_CALLS = {}
for _n in ("wp_send_json", "wp_send_json_success", "wp_send_json_error",
           "rest_ensure_response", "header", "register_rest_route"):
    _SINK_CALLS[_n] = "public-response"
for _n in ("error_log", "wc_get_logger", "file_put_contents", "var_dump",
           "print_r", "var_export", "fwrite", "fputs", "syslog",
           "trigger_error", "wp_die", "wp_mail", "mail", "send_email",
           "setcookie", "update_option", "add_option", "add_site_option",
           "update_site_option", "update_post_meta", "add_post_meta",
           "update_user_meta", "add_user_meta", "update_term_meta",
           "add_term_meta", "set_transient", "wp_remote_post",
           "wp_remote_get", "wp_remote_request", "curl_exec",
           "curl_setopt", "eval", "printf", "vprintf", "exec",
           "shell_exec", "system", "passthru", "proc_open", "popen",
           "alert", "prompt", "confirm",
           "wp_localize_script", "wp_add_inline_script"):
    _SINK_CALLS[_n] = "screen" if _n in (
        "printf", "vprintf", "wp_die", "wp_localize_script",
        "wp_add_inline_script") else "log"
for _n in ("esc_html", "esc_attr", "esc_textarea", "add_shortcode",
           "_e", "_ex", "esc_html_e", "esc_attr_e", "esc_html__",
           "esc_attr__"):
    _SINK_CALLS[_n] = "screen"
# First-argument sinks: the secret in the URL/target is the leak;
# a secret in a later header/context argument to its own service
# is the legitimate call pattern already covered by other sinks.
_FIRST_ARG_SINKS = {"file_get_contents": "log", "fopen": "log",
                    "wp_redirect": "log", "wp_safe_redirect": "log",
                    "readfile": "log", "file": "log"}
_SINK_METHODS = {"log": "log", "info": "log", "warning": "log",
                 "warn": "log",
                 "error": "log", "debug": "log", "critical": "log",
                 "alert": "log", "emergency": "log", "notice": "log",
                 "insertadjacenthtml": "screen",
                 "insertadjacenttext": "screen",
                 "insertadjacentelement": "screen",
                 "append": "screen", "appendchild": "screen",
                 "prepend": "screen", "replacechildren": "screen",
                 "before": "screen", "after": "screen",
                 "replacewith": "screen", "insertbefore": "screen",
                 "replacechild": "screen", "sethtml": "screen",
                 "appendto": "screen", "prependto": "screen",
                 "insertafter": "screen", "replaceall": "screen",
                 "html": "screen", "text": "screen",
                 "writeln": "screen", "writetext": "log",
                 "trace": "log", "pushstate": "log",
                 "replacestate": "log",
                 "send": "log",
                 "sendbeacon": "log", "setitem": "log",
                 "postmessage": "log", "setattribute": "screen",
                 "open": "log", "post": "log", "put": "log",
                 "patch": "log", "ajax": "log", "insert": "log",
                 "query": "log", "update": "log", "delete": "log",
                 "replace": "log", "addaddress": "log",
                 "addcc": "log", "addbcc": "log"}
# DOM insertion methods: the secret may be the argument
# (el.before(secret)) or the inserted node itself in the
# jQuery form ($(secret).appendTo(el)).
_DOM_INSERT_METHODS = {
    "insertadjacenthtml", "insertadjacenttext",
    "insertadjacentelement", "append", "appendchild", "prepend",
    "replacechildren", "before", "after", "replacewith",
    "insertbefore", "replacechild", "sethtml", "appendto",
    "prependto", "insertafter", "replaceall", "html", "text",
}
_TOOL_KEY = re.compile(
    r"^(?:tool[_\-]?(?:definition|schema|result|call)|function[_\-]?call"
    r"|system[_\-]?prompt|tool_choice)$", re.I)


def _bare(name):
    return name[1:] if name.startswith("$") else name


_SENSITIVE_PARTS = {
    "secret", "secrets", "token", "password", "passwd", "credential",
    "credentials", "wholesale", "iccid", "eid", "imsi", "msisdn",
    "iban", "dob", "margin", "passport", "email", "phone", "address",
    "cost", "otp", "ssn", "authorization", "cookie", "cookies",
    "auth", "pw", "pwd", "bearer", "csrf",
}
_SENSITIVE_PAIRS = {
    (a, b) for a in ("supplier", "vendor", "provider", "partner",
                      "reseller", "net", "trade", "buy", "unit", "raw",
                      "purchase", "cost")
    for b in ("cost", "price", "rate", "key", "secret", "token",
              "margin")
} | {
    (a, b) for a in ("api", "secret", "private", "auth", "signing",
                      "encryption", "access", "session", "refresh",
                      "bearer", "client", "webhook")
    for b in ("key", "secret", "token", "code")
} | {
    ("activation", "code"), ("activation", "secret"),
    ("activation", "link"), ("esim", "code"), ("qr", "code"),
    ("qr", "payload"), ("full", "name"), ("card", "number"),
    ("bank", "account"), ("national", "id"), ("personal", "data"),
    ("lpa", "code"), ("lpa", "string"), ("session", "id"),
    ("session", "key"), ("auth", "user"), ("auth", "pw"),
} | {
    (a, b) for a in ("customer", "user", "billing", "shipping")
    for b in ("email", "phone", "name", "address")
}
_SENSITIVE_JOINED = (
    "suppliercost", "supplierprice", "supplierrate", "vendorcost",
    "providercost", "partnercost", "resellercost", "netcost",
    "netprice", "tradeprice", "buyrate", "buyprice", "unitprice",
    "unitcost", "rawcost", "costprice", "purchaseprice", "apikey",
    "apisecret", "secretkey", "privatekey", "clientsecret",
    "webhooksecret", "accesstoken", "accesscode", "authtoken",
    "authkey", "bearertoken", "refreshtoken", "sessiontoken",
    "signingkey", "encryptionkey", "activationcode",
    "activationsecret", "activationlink", "esimcode", "fullname",
    "cardnumber", "bankaccount", "nationalid", "dateofbirth",
    "customeremail", "customerphone", "useremail", "userphone",
    "billingemail", "billingaddress", "shippingaddress", "qrcode",
    "qrpayload", "wholesale",
)


def _name_parts(name):
    name = _bare(str(name))
    name = re.sub(r"(?<=[a-z0-9])(?=[A-Z])", "_", name)
    name = re.sub(r"(?<=[A-Z])(?=[A-Z][a-z])", "_", name)
    return [w.lower() for w in re.split(r"[^A-Za-z0-9]+", name) if w]


def _is_sensitive_name(name):
    name = _bare(str(name))
    if _CONST_SENSITIVE.fullmatch(name):
        return True
    parts = _name_parts(name)
    if any(w in _SENSITIVE_PARTS for w in parts):
        return True
    if any(pair in _SENSITIVE_PAIRS
           for pair in zip(parts, parts[1:])):
        return True
    if parts[:3] == ["date", "of", "birth"] or "smdp" in parts:
        return True
    joined = "".join(parts)
    return any(j in joined for j in _SENSITIVE_JOINED)


def _is_whole_name(name):
    return bool(_WHOLE_NAME.fullmatch(_bare(str(name))))


def _literal_sensitive(literal, broad=False):
    """Sensitive field name as a key.  Broad form (array/meta/option
    keys) allows a site prefix such as chilly_supplier_cost; the
    exact form is a bare field name such as supplier_cost."""
    if literal is None:
        return False
    lit = literal.strip()
    if broad:
        return bool(_is_sensitive_name(lit)
                    or _CONST_SENSITIVE.search(lit))
    return bool(_is_sensitive_name(lit)
                or _CONST_SENSITIVE.fullmatch(lit))


class Origins(set):
    """Taint origins: '*' is a proven sensitive source; 'param:<name>'
    is a function parameter whose taint is decided at the call site."""
    __slots__ = ("line", "path")

    def __init__(self, items=(), line=None, path=None):
        super().__init__(items)
        self.line = line
        self.path = path

    def union(self, other):
        # Keep the (path, line) of a proven origin so a hit can be
        # attributed to the file/line that introduced the secret,
        # even when the sink is in an unchanged dependent file.
        candidates = [(o.path, o.line) for o in (self, other)
                      if getattr(o, "path", None) and o.line
                      and any(x.startswith("*") for x in o)]
        if candidates:
            path, line = min(candidates, key=lambda c: c[1])
        else:
            lines = [x for x in (self.line,
                                 getattr(other, "line", None)) if x]
            line = min(lines) if lines else None
            path = self.path or getattr(other, "path", None)
        return Origins(set(self) | set(other), line, path)

    __or__ = union

    def copy(self):
        return Origins(self, self.line, self.path)


def _clean():
    return Origins()


def _tainted(line=None, container=False):
    return Origins({"*:c" if container else "*"}, line)


def _is_proven(origins):
    return any(o.startswith("*") for o in origins)


def _containerize(origins, element=False):
    """Container variant of origins.  ':c' is a whole payload (safe
    fields pass); ':e' is a container proven to hold a secret in
    some element (an unknown field access still fails)."""
    suffix = ":e" if element else ":c"
    return Origins({o if o.endswith((":c", ":e")) else o + suffix
                    for o in origins}, origins.line, origins.path)


def _scalarize(origins):
    return Origins({o[:-2] if o.endswith((":c", ":e")) else o
                    for o in origins}, origins.line, origins.path)


# --- Tokeniser ---------------------------------------------------------
# Token: (kind, value, line, start, end, extra)
#   kind: var | ident | num | str | op
#   str extra: (literal_or_None, [interp token-lists], quote)
_OPS = ("?->", "===", "!==", "<=>", "**=", "<<=", ">>=", ">>>=", "...",
        "??=", "==>", "&&", "||", "==", "!=", "<=", ">=", "->", "=>",
        "::", "++", "--", "+=", "-=", "*=", "/=", "%=", ".=", "&=",
        "|=", "^=", "<<", ">>", ">>>", "**", "??", "?.")
_IDENT_START = re.compile(r"[A-Za-z_\x80-\xff]")
_IDENT_CHAR = re.compile(r"[A-Za-z0-9_\x80-\xff]")


def _interp_simple(text, i, line):
    """Parse $name, $name[bareword|num|$var], $name->prop at text[i]=='$'.
    Return (token_list, next_index) or (None, i)."""
    m = re.match(r"\$([A-Za-z_]\w*)", text[i:])
    if not m:
        return None, i
    name = "$" + m.group(1)
    j = i + m.end()
    toks = [("var", name, line, i, j, None)]
    if j < len(text) and text[j] == "[":
        m2 = re.match(r"\[\s*([A-Za-z_]\w*|\d+|\$[A-Za-z_]\w*)\s*\]",
                      text[j:])
        if m2:
            key = m2.group(1)
            toks.append(("op", "[", line, j, j + 1, None))
            if key.startswith("$"):
                toks.append(("var", key, line, j, j, None))
            elif key.isdigit():
                toks.append(("num", key, line, j, j, None))
            else:
                # Bareword array key: normalise to a string literal so
                # $plan[wholesale_cost] is judged like the quoted form.
                toks.append(("str", key, line, j, j, (key, [], "'")))
            toks.append(("op", "]", line, j, j, None))
            j += m2.end()
    elif text.startswith("->", j):
        m2 = re.match(r"->([A-Za-z_]\w*)", text[j:])
        if m2:
            toks.append(("op", "->", line, j, j + 2, None))
            toks.append(("ident", m2.group(1), line, j, j, None))
            j += m2.end()
    return toks, j


def _scan_interp_string(text, i, quote, line, js=False):
    """Scan a quoted/template/heredoc body starting after the opener.
    Returns (literal_or_None, interp_token_lists, next_index, end_line).
    For heredoc, quote is the marker and text starts at the body."""
    literal, interps, buf = [], [], []
    n = len(text)
    if quote in ("'", '"', "`"):
        i += 1
    while i < n:
        c = text[i]
        if quote in ("'", '"', "`") and c == quote:
            i += 1
            break
        if quote not in ("'", '"', "`"):
            # Heredoc terminator at line start.
            if (i == 0 or text[i - 1] == "\n"):
                m = re.match(r"[ \t]*" + re.escape(quote) + r"\b", text[i:])
                if m:
                    i += m.end()
                    break
        if c == "\n":
            line += 1
            buf.append(c)
            i += 1
            continue
        if c == "\\" and i + 1 < n:
            nxt = text[i + 1]
            if quote == "'" and nxt not in ("\\", "'"):
                buf.append(c)
            else:
                buf.append(nxt)
            i += 2
            continue
        interpolates = quote in ('"', "`") or quote not in ("'", '"', "`")
        if quote == "'" :
            interpolates = False
        if interpolates and js and text.startswith("${", i):
            depth, j = 1, i + 2
            while j < n and depth:
                if text[j] == "{":
                    depth += 1
                elif text[j] == "}":
                    depth -= 1
                j += 1
            frag = text[i + 2:j - 1]
            interps.append(_tokenize(frag, js=True, base_line=line))
            literal.append(None)
            i = j
            continue
        if interpolates and not js and text.startswith("{$", i):
            depth, j = 1, i + 1
            while j < n and depth:
                if text[j] in ("'", '"'):
                    q = text[j]
                    j += 1
                    while j < n and text[j] != q:
                        if text[j] == "\\":
                            j += 1
                        j += 1
                elif text[j] == "{":
                    depth += 1
                elif text[j] == "}":
                    depth -= 1
                j += 1
            frag = text[i + 1:j - 1]
            interps.append(_tokenize(frag, js=False, base_line=line))
            literal.append(None)
            line += frag.count("\n")
            i = j
            continue
        if interpolates and not js and text.startswith("${", i):
            depth, j = 1, i + 2
            while j < n and depth:
                if text[j] in ("'", '"'):
                    q = text[j]
                    j += 1
                    while j < n and text[j] != q:
                        if text[j] == "\\":
                            j += 1
                        j += 1
                elif text[j] == "{":
                    depth += 1
                elif text[j] == "}":
                    depth -= 1
                j += 1
            frag = text[i + 2:j - 1].strip()
            toks = _tokenize(frag, js=False, base_line=line)
            # ${api_key} / ${o->api_key} / ${a[api_key]}: the leading
            # bare name is the variable.
            if toks and toks[0][0] == "ident":
                t = toks[0]
                toks[0] = ("var", "$" + t[1], t[2], t[3], t[4], None)
            interps.append(toks)
            literal.append(None)
            line += frag.count("\n")
            i = j
            continue
        if interpolates and not js and c == "$":
            toks, j = _interp_simple(text, i, line)
            if toks:
                interps.append(toks)
                literal.append(None)
                i = j
                continue
        buf.append(c)
        i += 1
    lit = "".join(buf) if not interps else None
    return lit, interps, i, line


def _tokenize(text, js=False, base_line=1):
    toks, i, n, line = [], 0, len(text), base_line
    while i < n:
        c = text[i]
        if c == "\n":
            line += 1
            i += 1
            continue
        if c in " \t\r\f\v":
            i += 1
            continue
        start, tok_line = i, line
        # Comments (PHP # is a comment unless #[ attribute).
        if text.startswith("//", i) or (not js and c == "#"
                                        and not text.startswith("#[", i)):
            j = text.find("\n", i)
            i = n if j < 0 else j
            continue
        if text.startswith("/*", i):
            j = text.find("*/", i + 2)
            j = n if j < 0 else j + 2
            line += text[i:j].count("\n")
            i = j
            continue
        # Heredoc / nowdoc.
        if not js and text.startswith("<<<", i):
            m = re.match(r"<<<[ \t]*(?:'([A-Za-z_]\w*)'|\"([A-Za-z_]\w*)\""
                         r"|([A-Za-z_]\w*))", text[i:])
            if m:
                marker = m.group(1) or m.group(2) or m.group(3)
                nowdoc = bool(m.group(1))
                j = text.find("\n", i)
                if j < 0:
                    i = n
                    continue
                body_start = j + 1
                if nowdoc:
                    endm = re.search(r"(?m)^[ \t]*" + re.escape(marker)
                                     + r"\b", text[body_start:])
                    end = body_start + (endm.end() if endm else n - body_start)
                    lit = text[body_start:body_start + (endm.start()
                                                        if endm else 0)]
                    toks.append(("str", lit, tok_line, start, end,
                                 (lit, [], "'")))
                    line += text[i:end].count("\n")
                    i = end
                else:
                    lit, interps, end, line2 = _scan_interp_string(
                        text[body_start:], 0, marker, line + 1)
                    end += body_start
                    toks.append(("str", lit, tok_line, start, end,
                                 (lit, interps, '"')))
                    line = line2
                    i = end
                continue
        # Strings.
        if c in ("'", '"') or (js and c == "`") or (not js and c == "`"):
            # PHP backticks are shell execution, not a plain string:
            # keep the marker so evaluation can sink interpolated
            # secrets.  A JS template literal keeps the same marker
            # and the parser distinguishes it by language.
            quote = c
            lit, interps, end, line2 = _scan_interp_string(
                text, i, c, line, js=js)
            toks.append(("str", lit, tok_line, start, end,
                         (lit, interps, quote)))
            line = line2
            i = end
            continue
        # JS regex literal (only where an operand is expected).
        if js and c == "/" and (not toks or toks[-1][0] == "op"
                                or toks[-1][1] in ("return", "typeof",
                                                   "case", "in", "of")):
            j, in_class = i + 1, False
            while j < n and text[j] != "\n":
                if text[j] == "\\":
                    j += 1
                elif text[j] == "[":
                    in_class = True
                elif text[j] == "]":
                    in_class = False
                elif text[j] == "/" and not in_class:
                    break
                j += 1
            if j < n and text[j] == "/":
                j += 1
                while j < n and text[j].isalpha():
                    j += 1
                toks.append(("str", text[i:j], tok_line, start, j,
                             (text[i:j], [], "/")))
                i = j
                continue
        # Variables.
        if not js and c == "$":
            m = re.match(r"\$([A-Za-z_]\w*)", text[i:])
            if m:
                toks.append(("var", "$" + m.group(1), tok_line, start,
                             i + m.end(), None))
                i += m.end()
                continue
            toks.append(("op", "$", tok_line, start, i + 1, None))
            i += 1
            continue
        # Numbers (including signed handled by parser, leading-dot here).
        if c.isdigit() or (c == "." and i + 1 < n and text[i + 1].isdigit()):
            m = re.match(r"(?:0[xX][0-9a-fA-F_]+|0[bB][01_]+|0[oO][0-7_]+"
                         r"|(?:\d[\d_]*)?(?:\.\d[\d_]*)?(?:[eE][+-]?\d+)?"
                         r"|\d[\d_]*)", text[i:])
            toks.append(("num", m.group(0), tok_line, start,
                         i + m.end(), None))
            i += m.end()
            continue
        # Identifiers, including PHP namespaces Foo\Bar and \Foo\Bar.
        if _IDENT_START.match(c) or (not js and c == "\\"
                                     and i + 1 < n
                                     and _IDENT_START.match(text[i + 1])):
            j = i
            if text[j] == "\\":
                j += 1
            while j < n and _IDENT_CHAR.match(text[j]):
                j += 1
            if not js:
                while j + 1 < n and text[j] == "\\" \
                        and _IDENT_START.match(text[j + 1]):
                    j += 1
                    while j < n and _IDENT_CHAR.match(text[j]):
                        j += 1
            toks.append(("ident", text[i:j], tok_line, start, j, None))
            i = j
            continue
        matched = None
        for op in _OPS:
            if text.startswith(op, i):
                matched = op
                break
        if matched:
            toks.append(("op", matched, tok_line, start,
                         i + len(matched), None))
            i += len(matched)
            continue
        toks.append(("op", c, tok_line, start, i + 1, None))
        i += 1
    toks.append(("op", "<EOF>", line, n, n, None))
    return toks


# --- Parser ------------------------------------------------------------
_ASSIGN_OPS = {"=", ".=", "+=", "-=", "*=", "/=", "%=", "&=", "|=",
               "^=", "<<=", ">>=", "**=", "??="}
_CASTS = {"int", "integer", "bool", "boolean", "float", "double", "real",
          "string", "array", "object", "unset", "binary"}


class _Parser:
    def __init__(self, toks, js=False):
        self.toks, self.pos, self.js = toks, 0, js

    def peek(self, ahead=0):
        idx = min(self.pos + ahead, len(self.toks) - 1)
        return self.toks[idx]

    def next(self):
        tok = self.toks[self.pos]
        if self.pos < len(self.toks) - 1:
            self.pos += 1
        return tok

    def at_op(self, *ops):
        t = self.peek()
        return t[0] == "op" and t[1] in ops

    def at_ident(self, *names):
        t = self.peek()
        return t[0] == "ident" and t[1].lower() in names

    def eat_op(self, *ops):
        if self.at_op(*ops):
            return self.next()
        return None

    def eat_ident(self, *names):
        if self.at_ident(*names):
            return self.next()
        return None

    def expect_op(self, op):
        return self.eat_op(op)

    # -- program / statements --
    def parse_program(self, end_idents=()):
        stmts = []
        while True:
            t = self.peek()
            if t[1] == "<EOF>" or self.at_op("}"):
                break
            if t[0] == "ident" and t[1].lower() in end_idents:
                break
            before = self.pos
            stmt = self.parse_statement()
            if stmt:
                stmts.append(stmt)
            if self.pos == before:
                self.next()  # never stall on unknown syntax
        return stmts

    def _block_or_stmt(self):
        if self.eat_op("{"):
            body = self.parse_program()
            self.expect_op("}")
            return body
        if self.eat_op(":"):
            return None  # alternative syntax handled by caller
        stmt = self.parse_statement()
        return [stmt] if stmt else []

    def _alt_body(self, end_idents):
        body = self.parse_program(end_idents=end_idents)
        return body

    def parse_statement(self):
        t = self.peek()
        line = t[2]
        if self.eat_op(";"):
            return None
        if self.at_op("{"):
            self.next()
            body = self.parse_program()
            self.expect_op("}")
            return {"kind": "block", "line": line, "body": body}
        if t[0] == "ident":
            kw = t[1].lower()
            if kw in ("declare", "namespace", "use") and not self.js:
                # namespace Foo { ... } keeps its body.
                self.next()
                if kw == "namespace":
                    while not self.at_op(";", "{", "<EOF>"):
                        self.next()
                    if self.eat_op("{"):
                        body = self.parse_program()
                        self.expect_op("}")
                        return {"kind": "block", "line": line, "body": body}
                    self.eat_op(";")
                    return None
                self._skip_to_semi()
                return None
            if kw in ("abstract", "final", "readonly") \
                    and self.peek(1)[0] == "ident" \
                    and self.peek(1)[1].lower() in (
                        "class", "interface", "trait", "enum", "function"):
                self.next()
                return self.parse_statement()
            if kw in ("class", "interface", "trait", "enum"):
                return self._parse_class_decl()
            if kw == "function" or (kw == "async" and self.peek(1)[0]
                                    == "ident"
                                    and self.peek(1)[1].lower()
                                    == "function"):
                if kw == "async":
                    self.next()
                node = self._parse_function()
                if node[4]:  # named declaration
                    return {"kind": "funcdecl", "line": line, "node": node}
                self.eat_op(";")
                return {"kind": "expr", "line": line, "expr": node}
            if kw == "if":
                return self._parse_if()
            if kw == "foreach" and not self.js:
                return self._parse_foreach()
            if kw == "for":
                return self._parse_for()
            if kw == "while":
                self.next()
                cond = self._paren_expr()
                if self.at_op(":"):
                    self.next()
                    body = self._alt_body(("endwhile",))
                    self.eat_ident("endwhile")
                    self.eat_op(";")
                else:
                    body = self._block_or_stmt()
                return {"kind": "loop", "line": line, "exprs": [cond],
                        "body": body}
            if kw == "do":
                self.next()
                body = self._block_or_stmt()
                self.eat_ident("while")
                cond = self._paren_expr()
                self.eat_op(";")
                return {"kind": "loop", "line": line, "exprs": [cond],
                        "body": body, "do": True}
            if kw == "switch":
                return self._parse_switch()
            if kw == "try":
                return self._parse_try()
            if kw == "return":
                self.next()
                expr = None
                if not self.at_op(";", "}", "<EOF>"):
                    expr = self.parse_expr()
                self.eat_op(";")
                return {"kind": "return", "line": line, "expr": expr}
            if kw == "echo" and not self.js:
                self.next()
                exprs = [self.parse_expr()]
                while self.eat_op(","):
                    exprs.append(self.parse_expr())
                self.eat_op(";")
                return {"kind": "echo", "line": line, "exprs": exprs}
            if kw == "throw":
                self.next()
                expr = self.parse_expr()
                self.eat_op(";")
                return {"kind": "throw", "line": line, "expr": expr}
            if kw == "global" and not self.js:
                self.next()
                names = []
                while not self.at_op(";", "<EOF>"):
                    tok = self.next()
                    if tok[0] == "var":
                        names.append(tok[1])
                self.eat_op(";")
                return {"kind": "global", "line": line, "names": names}
            if kw == "static" and not self.js:
                nxt = self.peek(1)
                if nxt[0] == "ident" and nxt[1].lower() in (
                        "function", "class"):
                    self.next()
                    return self.parse_statement()
                if nxt[0] == "var":
                    self.next()
                    return self._parse_decl_list(line)
                # static:: / static fn fall through to expression.
            if kw in ("const", "let", "var") and self.js:
                self.next()
                return self._parse_decl_list(line)
            if kw == "var" and not self.js:
                self.next()
                return self._parse_decl_list(line)
            if kw == "const" and not self.js:
                self._skip_to_semi()
                return None
            if kw in ("break", "continue"):
                self._skip_to_semi()
                return None
            if kw == "goto":
                self._skip_to_semi()
                return None
            if kw in ("export", "import") and self.js:
                # export default <expr/function/class>; import ...;
                self.next()
                if self.eat_ident("default"):
                    if self.at_ident("function", "class", "async"):
                        return self.parse_statement()
                    expr = self.parse_expr()
                    self.eat_op(";")
                    return {"kind": "expr", "line": line, "expr": expr}
                if self.at_op("("):
                    expr = self.parse_expr()
                    self.eat_op(";")
                    return {"kind": "expr", "line": line, "expr": expr}
                self._skip_to_semi()
                return None
            if kw in ("public", "private", "protected", "abstract",
                      "final", "static", "readonly", "var") \
                    and self._looks_like_member():
                return self._parse_member()
            # Label: ident ':'
            if self.peek(1)[1] == ":" and self.peek(1)[0] == "op":
                self.next()
                self.next()
                return self.parse_statement()
        expr = self.parse_expr()
        self.eat_op(";")
        return {"kind": "expr", "line": line, "expr": expr}

    def _looks_like_member(self):
        # Inside a class body the caller handles members; at top level
        # only treat as member if a function/var follows the modifiers.
        i = self.pos
        while self.toks[i][0] == "ident" and self.toks[i][1].lower() in (
                "public", "private", "protected", "abstract", "final",
                "static", "readonly", "var"):
            i += 1
        t = self.toks[i]
        return t[0] == "var" or (t[0] == "ident" and t[1].lower()
                                 in ("function", "const"))

    def _skip_to_semi(self):
        depth = 0
        while True:
            t = self.peek()
            if t[1] == "<EOF>":
                return
            if t[0] == "op":
                if t[1] in ("(", "[", "{"):
                    depth += 1
                elif t[1] in (")", "]"):
                    depth -= 1
                elif t[1] == "}":
                    if depth == 0:
                        return
                    depth -= 1
                elif t[1] == ";" and depth == 0:
                    self.next()
                    return
            self.next()

    def _paren_expr(self):
        self.expect_op("(")
        expr = self.parse_expr()
        self.expect_op(")")
        return expr

    def _parse_if(self):
        line = self.next()[2]
        cond = self._paren_expr()
        if self.at_op(":"):
            self.next()
            body = self._alt_body(("elseif", "else", "endif"))
            branches = [(cond, body)]
            while self.eat_ident("elseif"):
                c = self._paren_expr()
                self.expect_op(":")
                branches.append((c, self._alt_body(
                    ("elseif", "else", "endif"))))
            else_body = None
            if self.eat_ident("else"):
                self.expect_op(":")
                else_body = self._alt_body(("endif",))
            self.eat_ident("endif")
            self.eat_op(";")
            return {"kind": "if", "line": line, "branches": branches,
                    "else": else_body}
        branches = [(cond, self._block_or_stmt())]
        else_body = None
        while True:
            if self.eat_ident("elseif"):
                c = self._paren_expr()
                branches.append((c, self._block_or_stmt()))
            elif self.eat_ident("else"):
                if self.at_ident("if"):
                    else_body = [self._parse_if()]
                else:
                    else_body = self._block_or_stmt()
                break
            else:
                break
        return {"kind": "if", "line": line, "branches": branches,
                "else": else_body}

    def _parse_foreach(self):
        line = self.next()[2]
        self.expect_op("(")
        source = self.parse_expr()
        self.eat_ident("as")
        self.eat_op("&")
        first = self.parse_expr()
        key_target, value_target = None, first
        if self.eat_op("=>"):
            key_target = first
            self.eat_op("&")
            value_target = self.parse_expr()
        self.expect_op(")")
        if self.at_op(":"):
            self.next()
            body = self._alt_body(("endforeach",))
            self.eat_ident("endforeach")
            self.eat_op(";")
        else:
            body = self._block_or_stmt()
        return {"kind": "foreach", "line": line, "source": source,
                "key": key_target, "value": value_target, "body": body}

    def _parse_for(self):
        line = self.next()[2]
        self.expect_op("(")
        init = []
        # JS: for (const x of y) / for (x in y)
        if self.js and self.at_ident("const", "let", "var"):
            self.next()
            decl = self._parse_decl_list(line, in_for=True)
            init.append(decl)
            if self.eat_ident("of", "in"):
                source = self.parse_expr()
                self.expect_op(")")
                body = self._block_or_stmt()
                target = decl["decls"][0][0] if decl["decls"] else None
                return {"kind": "foreach", "line": line, "source": source,
                        "key": None, "value": target, "body": body}
        else:
            while not self.at_op(";", "<EOF>"):
                if self.at_ident("of", "in") and self.js and init:
                    self.next()
                    source = self.parse_expr()
                    self.expect_op(")")
                    body = self._block_or_stmt()
                    return {"kind": "foreach", "line": line,
                            "source": source, "key": None,
                            "value": init[0], "body": body}
                init.append(self.parse_expr())
                if not self.eat_op(","):
                    break
        self.expect_op(";")
        cond = None
        if not self.at_op(";"):
            cond = self.parse_expr()
        self.expect_op(";")
        step = []
        while not self.at_op(")", "<EOF>"):
            step.append(self.parse_expr())
            if not self.eat_op(","):
                break
        self.expect_op(")")
        if self.at_op(":"):
            self.next()
            body = self._alt_body(("endfor",))
            self.eat_ident("endfor")
            self.eat_op(";")
        else:
            body = self._block_or_stmt()
        exprs = [e for e in init + [cond] + step if e is not None]
        return {"kind": "loop", "line": line, "exprs": exprs, "body": body,
                "init_stmts": [d for d in init if isinstance(d, dict)]}

    def _parse_switch(self):
        line = self.next()[2]
        subject = self._paren_expr()
        cases = []
        if self.eat_op("{") or self.eat_op(":"):
            while not self.at_op("}", "<EOF>") \
                    and not self.at_ident("endswitch"):
                if self.eat_ident("case"):
                    cond = self.parse_expr()
                    self.eat_op(":") or self.eat_op(";")
                    body = self.parse_program(
                        end_idents=("case", "default", "endswitch"))
                    cases.append((cond, body))
                elif self.eat_ident("default"):
                    self.eat_op(":") or self.eat_op(";")
                    body = self.parse_program(
                        end_idents=("case", "default", "endswitch"))
                    cases.append((None, body))
                else:
                    self.next()
            self.expect_op("}")
            self.eat_ident("endswitch")
            self.eat_op(";")
        return {"kind": "switch", "line": line, "expr": subject,
                "cases": cases}

    def _parse_try(self):
        line = self.next()[2]
        body = self._block_or_stmt()
        catches = []
        while self.eat_ident("catch"):
            var_name = None
            if self.eat_op("("):
                depth = 1
                while depth and not self.at_op("<EOF>"):
                    tok = self.next()
                    if tok[1] == "(":
                        depth += 1
                    elif tok[1] == ")":
                        depth -= 1
                    elif tok[0] in ("var", "ident"):
                        var_name = tok[1]
            catches.append((var_name, self._block_or_stmt()))
        finally_body = None
        if self.eat_ident("finally"):
            finally_body = self._block_or_stmt()
        return {"kind": "try", "line": line, "body": body,
                "catches": catches, "finally": finally_body}

    def _parse_decl_list(self, line, in_for=False):
        decls = []
        while True:
            target = self.parse_primary()
            target = self._postfix(target)
            init = None
            if self.eat_op("="):
                init = self.parse_assignment()
            decls.append((target, init))
            if in_for or not self.eat_op(","):
                break
        if not in_for:
            self.eat_op(";")
        return {"kind": "decl", "line": line, "decls": decls}

    def _skip_attributes(self):
        while self.at_op("#") and self.peek(1)[1] == "[":
            self.next()
            depth = 0
            while not self.at_op("<EOF>"):
                tok = self.next()
                if tok[1] == "[":
                    depth += 1
                elif tok[1] == "]":
                    depth -= 1
                    if depth == 0:
                        break

    def _parse_params(self):
        params = []
        self.expect_op("(")
        while not self.at_op(")", "<EOF>"):
            self._skip_attributes()
            by_ref = bool(self.eat_op("&"))
            variadic = bool(self.eat_op("..."))
            # Skip type hints / promoted-property modifiers until the var.
            name, default = None, None
            while not self.at_op(",", ")", "=", "<EOF>"):
                tok = self.peek()
                if tok[0] == "var" or (self.js and tok[0] == "ident"
                                       and name is None
                                       and self.peek(1)[1]
                                       in (",", ")", "=")):
                    name = self.next()[1]
                    break
                if tok[1] in ("[", "{") and self.js:
                    name = self.parse_primary()  # destructured param
                    break
                if tok[1] == "&":
                    by_ref = True
                if tok[1] == "...":
                    variadic = True
                self.next()
            if self.eat_op("="):
                default = self.parse_assignment()
            if name is not None:
                params.append({"name": name, "default": default,
                               "by_ref": by_ref, "variadic": variadic})
            if not self.eat_op(","):
                break
        self.expect_op(")")
        return params

    def _parse_function(self):
        line = self.next()[2]  # function
        self.eat_op("&")
        name = None
        if self.peek()[0] == "ident":
            name = self.next()[1]
        params = self._parse_params()
        use_vars = []
        if self.eat_ident("use"):
            self.expect_op("(")
            while not self.at_op(")", "<EOF>"):
                by_ref = bool(self.eat_op("&"))
                tok = self.next()
                if tok[0] == "var":
                    use_vars.append((tok[1], by_ref))
                self.eat_op(",")
            self.expect_op(")")
        # Return type.
        if self.eat_op(":"):
            while not self.at_op("{", ";", "<EOF>"):
                self.next()
        body = []
        if self.eat_op("{"):
            body = self.parse_program()
            self.expect_op("}")
        else:
            self.eat_op(";")
        return ("closure", line, params, body, name, use_vars, None)

    def _parse_class_decl(self):
        line = self.next()[2]
        name = None
        if self.peek()[0] == "ident" \
                and self.peek()[1].lower() not in ("extends", "implements"):
            name = self.next()[1]
        # Skip extends/implements/args until body.
        depth = 0
        while not self.at_op("<EOF>"):
            if self.at_op("{") and depth == 0:
                break
            tok = self.next()
            if tok[1] in ("(", "["):
                depth += 1
            elif tok[1] in (")", "]"):
                depth -= 1
        methods, props = [], []
        if self.eat_op("{"):
            while not self.at_op("}", "<EOF>"):
                before = self.pos
                member = self._parse_member()
                if member:
                    if member["kind"] == "funcdecl":
                        methods.append(member)
                    else:
                        props.append(member)
                if self.pos == before:
                    self.next()
            self.expect_op("}")
        return {"kind": "classdecl", "line": line, "name": name,
                "methods": methods, "props": props}

    def _parse_member(self):
        line = self.peek()[2]
        self._skip_attributes()
        while self.peek()[0] == "ident" and self.peek()[1].lower() in (
                "public", "private", "protected", "abstract", "final",
                "static", "readonly", "var", "async", "get", "set"):
            # JS get/set only when a method name follows.
            if self.peek()[1].lower() in ("get", "set") \
                    and self.peek(2)[1] != "(":
                break
            self.next()
            self._skip_attributes()
        if self.at_ident("function"):
            node = self._parse_function()
            return {"kind": "funcdecl", "line": line, "node": node}
        if self.at_ident("const"):
            self._skip_to_semi()
            return None
        if self.at_ident("use"):
            self._skip_to_semi()
            return None
        if self.at_ident("case"):  # enum case
            self._skip_to_semi()
            return None
        # Property / JS field / JS method name(...){...}
        if self.peek()[0] in ("var", "ident", "str"):
            # JS method: name ( params ) { body }
            if self.js and self.peek(1)[1] == "(":
                name = self.next()[1]
                params = self._parse_params()
                body = []
                if self.eat_op("{"):
                    body = self.parse_program()
                    self.expect_op("}")
                node = ("closure", line, params, body, name, [], None)
                return {"kind": "funcdecl", "line": line, "node": node}
            # Typed property: skip type idents until the var.
            while self.peek()[0] == "ident" \
                    and self.peek(1)[0] in ("var", "ident"):
                self.next()
            decl = self._parse_decl_list(line)
            return decl
        if self.at_op("#"):  # JS private field #x
            self.next()
            return self._parse_member()
        self._skip_to_semi()
        return None

    # -- expressions --
    def parse_expr(self):
        return self._parse_logical_word()

    def _parse_logical_word(self):
        node = self.parse_assignment()
        while self.at_ident("or", "and", "xor"):
            op = self.next()
            rhs = self.parse_assignment()
            node = ("binary", op[2], op[1].lower(), node, rhs)
        return node

    def parse_assignment(self):
        node = self._parse_ternary()
        if self.peek()[0] == "op" and self.peek()[1] in _ASSIGN_OPS:
            op = self.next()
            by_ref = bool(self.eat_op("&"))  # reference assignment
            rhs = self.parse_assignment()
            if by_ref:
                rhs = ("ref", op[2], rhs)
            return ("assign", op[2], node, op[1], rhs)
        if self.js and self.eat_op("=>"):
            # Arrow function with a single-identifier parameter.
            params = []
            if node[0] in ("var", "ident"):
                params = [{"name": node[2], "default": None,
                           "by_ref": False, "variadic": False}]
            if self.eat_op("{"):
                body = self.parse_program()
                self.expect_op("}")
                return ("closure", node[1], params, body, None, [], None)
            expr = self.parse_assignment()
            return ("closure", node[1], params, [], None, [], expr)
        return node

    def _parse_ternary(self):
        node = self._parse_binary(0)
        if self.at_op("?"):
            line = self.next()[2]
            if self.at_op(":"):
                then = None
            else:
                then = self.parse_expr()
            self.expect_op(":")
            otherwise = self._parse_ternary()
            return ("ternary", line, node, then, otherwise)
        return node

    _BIN_LEVELS = (
        ("??",),
        ("||",),
        ("&&",),
        ("|",),
        ("^",),
        ("&",),
        ("==", "!=", "===", "!==", "<=>"),
        ("<", ">", "<=", ">="),
        ("<<", ">>", ">>>"),
        ("+", "-", "."),
        ("*", "/", "%"),
    )

    def _parse_binary(self, level):
        if level >= len(self._BIN_LEVELS):
            return self._parse_unary()
        node = self._parse_binary(level + 1)
        while True:
            t = self.peek()
            if t[0] == "op" and t[1] in self._BIN_LEVELS[level]:
                # JS: '.' is member access, handled in postfix, and
                # '&' before a var in call args is reference; binary
                # context here is fine.
                if self.js and t[1] == ".":
                    break
                op = self.next()
                rhs = self._parse_binary(level) if op[1] == "??" \
                    else self._parse_binary(level + 1)
                node = ("binary", op[2], op[1], node, rhs)
            elif t[0] == "ident" and t[1].lower() == "instanceof" \
                    and level == 7:
                op = self.next()
                rhs = self._parse_unary()
                node = ("binary", op[2], "instanceof", node, rhs)
            elif self.js and t[0] == "ident" \
                    and t[1].lower() in ("in", "of") and level == 7:
                op = self.next()
                rhs = self._parse_binary(level + 1)
                node = ("binary", op[2], op[1].lower(), node, rhs)
            else:
                break
        return node

    def _parse_unary(self):
        t = self.peek()
        if t[0] == "op" and t[1] in ("!", "-", "+", "~", "++", "--", "@"):
            op = self.next()
            node = self._parse_unary()
            return ("unary", op[2], op[1], node)
        if t[0] == "op" and t[1] == "&":
            op = self.next()
            node = self._parse_unary()
            return ("ref", op[2], node)
        if t[0] == "op" and t[1] == "...":
            op = self.next()
            node = self._parse_unary()
            return ("spread", op[2], node)
        if t[0] == "ident" and t[1].lower() in (
                "typeof", "void", "delete", "await", "yield", "clone",
                "new", "print", "include", "include_once", "require",
                "require_once", "throw"):
            kw = t[1].lower()
            self.next()
            if kw == "new":
                return self._parse_new(t[2])
            node = self._parse_unary() if not self.at_op(
                ";", ",", ")", "]", "}", "<EOF>") else None
            kind = {"print": "print", "throw": "throwexpr",
                    "yield": "yield", "clone": "clone"}.get(kw, "unary")
            if kw.startswith(("include", "require")):
                kind = "include"
            if kind == "unary":
                return ("unary", t[2], kw, node)
            return (kind, t[2], node)
        # Cast: (int) $x
        if self.at_op("(") and self.peek(1)[0] == "ident" \
                and self.peek(1)[1].lower() in _CASTS \
                and self.peek(2)[1] == ")":
            line = self.next()[2]
            cast = self.next()[1].lower()
            self.next()
            node = self._parse_unary()
            return ("cast", line, cast, node)
        node = self.parse_primary()
        node = self._postfix(node)
        # Power binds tighter than unary on the right.
        if self.at_op("**"):
            op = self.next()
            rhs = self._parse_unary()
            node = ("binary", op[2], "**", node, rhs)
        if self.peek()[0] == "op" and self.peek()[1] in ("++", "--"):
            op = self.next()
            node = ("unary", op[2], "post" + op[1], node)
        return node

    def _parse_new(self, line):
        if self.at_ident("class"):
            decl = self._parse_class_decl()
            return ("new", line, ("ident", line, "class"), [],
                    decl["methods"])
        # Class name / variable / access chain, then optional args.
        node = self.parse_primary()
        # Consume :: / -> chain without treating ( as a plain call yet.
        while self.at_op("::", "->", "?->"):
            op = self.next()
            name_tok = self.next()
            node = ("access", op[2], node, None, name_tok[1], op[1])
        args = []
        if self.at_op("("):
            args = self._parse_args()
        node = self._postfix(("new", line, node, args, []))
        return node

    def _parse_args(self):
        args = []
        self.expect_op("(")
        if self.at_op("...") and self.peek(1)[1] == ")":
            self.next()
            self.next()
            return [("...", None, True)]  # first-class callable
        while not self.at_op(")", "<EOF>"):
            spread = bool(self.eat_op("..."))
            self.eat_op("&")
            # Named argument: name: expr (PHP 8 / JS object shorthand
            # is handled in array/object parsing, not here).
            arg_name = None
            if self.peek()[0] == "ident" and self.peek(1)[1] == ":" \
                    and not self.js:
                arg_name = self.next()[1]
                self.next()
            args.append((arg_name, self.parse_assignment(), spread))
            if not self.eat_op(","):
                break
        self.expect_op(")")
        return args

    def _postfix(self, node):
        while True:
            t = self.peek()
            if t[0] == "op" and t[1] == "[":
                self.next()
                key = None
                if not self.at_op("]"):
                    key = self.parse_expr()
                self.expect_op("]")
                node = ("access", t[2], node, key, None, "[")
            elif t[0] == "op" and t[1] in ("->", "?->", "::", ".", "?."):
                if self.js and t[1] in ("->", "::"):
                    break
                if not self.js and t[1] in (".", "?."):
                    break
                op = self.next()
                # Static property Foo::$prop is a named property;
                # ->$var is a dynamic property.
                if op[1] == "::" and self.peek()[0] == "var":
                    name_tok = self.next()
                    node = ("access", op[2], node, None,
                            name_tok[1][1:], op[1])
                elif self.peek()[0] == "var":
                    name_node = ("var", self.peek()[2], self.next()[1])
                    node = ("access", op[2], node, name_node,
                            "\0dynamic" if op[1] in ("->", "?->", ".",
                                                     "?.") else None,
                            op[1])
                elif self.at_op("{"):
                    self.next()
                    key = self.parse_expr()
                    self.expect_op("}")
                    node = ("access", op[2], node, key,
                            "\0dynamic" if op[1] in ("->", "?->", ".",
                                                     "?.") else None,
                            op[1])
                elif self.at_op("["):
                    self.next()
                    key = self.parse_expr()
                    self.expect_op("]")
                    node = ("access", op[2], node, key, None, op[1])
                else:
                    name_tok = self.next()
                    name = name_tok[1]
                    if self.js and name == "#" :
                        name = self.next()[1]
                    node = ("access", op[2], node, None, name, op[1])
                if self.at_op("("):
                    args = self._parse_args()
                    node = ("call", op[2], node, args)
            elif t[0] == "op" and t[1] == "(":
                args = self._parse_args()
                node = ("call", t[2], node, args)
            elif t[0] == "op" and t[1] == "{" and not self.js:
                # Legacy string offset $s{0}
                self.next()
                key = self.parse_expr()
                self.expect_op("}")
                node = ("access", t[2], node, key, None, "[")
            elif t[0] == "str" and self.js:
                # Tagged template literal.
                self.next()
                node = ("call", t[2], node,
                        [(None, self._string_node(t), False)])
            else:
                break
        return node

    def _string_node(self, tok):
        literal, interps, quote = tok[5]
        nodes = []
        for frag in interps:
            sub = _Parser(frag, js=self.js)
            nodes.append(sub.parse_expr())
        marker = "backtick" if quote == "`" and not self.js else quote
        return ("str", tok[2], literal, nodes, marker)

    def _parse_array_items(self, closer):
        items = []
        while not self.at_op(closer, "<EOF>"):
            if self.eat_op(","):
                continue
            spread = bool(self.eat_op("..."))
            self.eat_op("&")
            # JS object method / getter: name ( ... ) { ... }
            if self.js and closer == "}" and self.peek()[0] in (
                    "ident", "str") and self.peek(1)[1] == "(":
                name = self.next()[1]
                params = self._parse_params()
                body = []
                if self.eat_op("{"):
                    body = self.parse_program()
                    self.expect_op("}")
                node = ("closure", self.peek()[2], params, body, name,
                        [], None)
                items.append((("str", node[1], name, []), node))
            else:
                first = self.parse_assignment()
                if self.eat_op("=>"):
                    self.eat_op("&")
                    value = self.parse_assignment()
                    items.append((first, value))
                elif self.js and closer == "}" and self.eat_op(":"):
                    value = self.parse_assignment()
                    key = first
                    if key[0] == "ident":
                        key = ("str", key[1], key[2], [])
                    items.append((key, value))
                elif spread:
                    items.append((None, ("spread", first[1], first)))
                else:
                    items.append((None, first))
            if not self.eat_op(","):
                break
        self.expect_op(closer)
        return items

    def parse_primary(self):
        t = self.peek()
        line = t[2]
        if t[0] == "var":
            self.next()
            return ("var", line, t[1])
        if t[0] == "num":
            self.next()
            return ("num", line, t[1])
        if t[0] == "str":
            self.next()
            return self._string_node(t)
        if t[0] == "op":
            if t[1] == "(":
                # JS arrow params: (a, b) => ...
                if self.js:
                    depth, j = 0, self.pos
                    while j < len(self.toks):
                        if self.toks[j][1] == "(":
                            depth += 1
                        elif self.toks[j][1] == ")":
                            depth -= 1
                            if depth == 0:
                                break
                        j += 1
                    if j + 1 < len(self.toks) \
                            and self.toks[j + 1][1] == "=>":
                        params = self._parse_params()
                        self.next()  # =>
                        if self.eat_op("{"):
                            body = self.parse_program()
                            self.expect_op("}")
                            return ("closure", line, params, body, None,
                                    [], None)
                        expr = self.parse_assignment()
                        return ("closure", line, params, [], None, [],
                                expr)
                self.next()
                node = self.parse_expr()
                # Comma expression (JS) / parenthesised list.
                while self.eat_op(","):
                    node = ("binary", line, ",", node, self.parse_expr())
                self.expect_op(")")
                return node
            if t[1] == "[":
                self.next()
                items = self._parse_array_items("]")
                return ("array", line, items)
            if t[1] == "{" and self.js:
                self.next()
                items = self._parse_array_items("}")
                return ("object", line, items)
            if t[1] == "$":
                # $$var or ${expr}: variable variable.
                self.next()
                if self.at_op("{"):
                    self.next()
                    inner = self.parse_expr()
                    self.expect_op("}")
                    return ("dynamic", line, inner)
                inner = self.parse_primary()
                return ("dynamic", line, inner)
            if t[1] == "#":
                self._skip_attributes()
                return self.parse_primary()
            self.next()
            return ("unknown", line, t[1])
        if t[0] == "ident":
            kw = t[1].lower()
            if kw == "function" or (kw == "async" and self.peek(1)[0]
                                    == "ident"
                                    and self.peek(1)[1].lower()
                                    == "function"):
                if kw == "async":
                    self.next()
                return self._parse_function()
            if kw == "fn" and not self.js:
                self.next()
                self.eat_op("&")
                params = self._parse_params()
                use_vars = []
                if self.eat_op(":"):
                    while not self.at_op("=>", "<EOF>"):
                        self.next()
                self.expect_op("=>")
                expr = self.parse_assignment()
                return ("closure", line, params, [], None, use_vars, expr)
            if kw == "match" and not self.js \
                    and self.peek(1)[1] == "(":
                self.next()
                subject = self._paren_expr()
                arms = []
                if self.eat_op("{"):
                    while not self.at_op("}", "<EOF>"):
                        if self.eat_ident("default"):
                            conds = None
                        else:
                            conds = [self.parse_assignment()]
                            while self.eat_op(","):
                                if self.at_op("=>"):
                                    break
                                conds.append(self.parse_assignment())
                        self.expect_op("=>")
                        arms.append((conds, self.parse_assignment()))
                        self.eat_op(",")
                    self.expect_op("}")
                return ("match", line, subject, arms)
            if kw == "array" and self.peek(1)[1] == "(":
                self.next()
                self.next()
                items = self._parse_array_items(")")
                return ("array", line, items)
            if kw == "list" and self.peek(1)[1] == "(":
                self.next()
                self.next()
                items = self._parse_array_items(")")
                return ("array", line, items)
            if kw in ("isset", "empty", "unset", "eval", "exit", "die"):
                self.next()
                args = []
                if self.at_op("("):
                    args = self._parse_args()
                elif kw in ("exit", "die") and not self.at_op(
                        ";", ",", ")", "]", "}", "<EOF>"):
                    args = [(None, self.parse_assignment(), False)]
                return ("call", line, ("ident", line, kw), args)
            if kw == "static" and self.peek(1)[0] == "ident" \
                    and self.peek(1)[1].lower() in ("function", "fn"):
                self.next()
                return self.parse_primary()
            if kw == "class" and self.js:
                decl = self._parse_class_decl()
                return ("new", line, ("ident", line, "class"), [],
                        decl["methods"])
            self.next()
            return ("ident", line, t[1])
        self.next()
        return ("unknown", line, str(t[1]))


# --- Taint evaluation --------------------------------------------------
class _Summary:
    __slots__ = ("params", "returns", "sink_params", "global_assign",
                 "prop_assign", "param_assign", "unconditional",
                 "sink_props", "return_paths", "sink_key_params", "path")

    def __init__(self, params):
        self.params = params
        self.returns = Origins()
        self.sink_params = {}      # param name -> sink class
        self.global_assign = {}    # var name -> Origins
        self.prop_assign = {}      # property name -> Origins
        self.param_assign = {}     # by-ref param name -> Origins
        self.unconditional = []    # (line, sink) proven '*' leaks
        self.sink_props = {}       # property path -> sink class
        self.return_paths = {}     # element path tuple -> Origins
        self.sink_key_params = {}  # key-selector param -> sink class
        self.path = None

    def key(self):
        return (tuple(sorted(self.returns)),
                tuple(sorted(self.sink_params.items())),
                tuple((k, tuple(sorted(v))) for k, v
                      in sorted(self.global_assign.items())),
                tuple((k, tuple(sorted(v))) for k, v
                      in sorted(self.prop_assign.items())),
                tuple(sorted(self.sink_props.items())),
                tuple((k, tuple(sorted(v))) for k, v
                      in sorted(self.return_paths.items())),
                tuple(sorted(self.sink_key_params.items())))


class _Ctx:
    def __init__(self, analyzer, path, record=True, summary=None,
                 top_level=True):
        self.analyzer = analyzer
        self.path = path
        self.record = record
        self.summary = summary
        self.top_level = top_level
        self.return_origins = Origins()
        self.return_paths = {}
        self.assigned = {}         # top-level path -> Origins (seed)
        self.globals_declared = set()
        self.array_item_origins = {}  # id(array node) -> item origins
        self.call_paths = {}          # id(call node) -> element paths

    def child(self, summary=None, top_level=False):
        ctx = _Ctx(self.analyzer, self.path, self.record,
                   summary if summary is not None else self.summary,
                   top_level)
        ctx.assigned = self.assigned
        ctx.globals_declared = self.globals_declared
        ctx.array_item_origins = self.array_item_origins
        ctx.call_paths = self.call_paths
        return ctx

    def hit(self, line, sink, origins):
        """Record a sink reach. '*' origins are a proven leak now;
        param origins are remembered in the function summary and
        decided at the call site."""
        if not origins:
            return
        if self.summary is not None:
            for origin in origins:
                base = origin[:-2] if origin.endswith((":c", ":e")) \
                    else origin
                if base.startswith("keyparam:"):
                    self.summary.sink_key_params.setdefault(
                        base[9:], sink)
                elif base.startswith("param:"):
                    self.summary.sink_params.setdefault(
                        base[6:], sink)
                elif base.startswith("prop:"):
                    self.summary.sink_props.setdefault(
                        base[5:], sink)
            if _is_proven(origins):
                entry = (line, sink)
                if entry not in self.summary.unconditional:
                    self.summary.unconditional.append(entry)
            return
        if _is_proven(origins) and self.record:
            self.analyzer.add_hit(self.path, line, sink, origins)


def _env_copy(env):
    return {k: [v[0].copy(), v[1], v[2], v[3]] for k, v in env.items()}


def _env_merge(envs):
    merged = {}
    for env in envs:
        for name, entry in env.items():
            if name not in merged:
                merged[name] = [entry[0].copy(), entry[1], entry[2],
                                entry[3]]
            else:
                cur = merged[name]
                cur[0] = cur[0].union(entry[0])
                lines = [x for x in (cur[1], entry[1]) if x]
                cur[1] = min(lines) if lines else None
                if cur[2] is None:
                    cur[2] = entry[2]
                if cur[3] != entry[3]:
                    cur[3] = None
    return merged


class _Analyzer:
    def __init__(self, files, added=None):
        self.files = files
        self.added = added or {}
        self.hits = []
        self._hit_keys = set()
        self.functions = {}        # lower name -> _Summary
        self.methods = {}          # lower method name -> [_Summary]
        self._decl_nodes = []      # (path, closure node, is_method)
        self._summary_cache = {}
        self.seed = {}             # var name -> Origins
        self.prop_taint = {}       # property name -> Origins
        self.const_taint = {}      # define() name -> Origins
        self._call_prop_origins = {}
        self.programs = {}         # path -> (stmts, js, script_stmts)
        self.legacy = {}
        for path, text in files.items():
            self._prepare(path, text)

    # -- preparation --
    def _prepare(self, path, text):
        low = path.lower()
        if low.endswith((".js", ".mjs", ".ts", ".tsx", ".jsx")):
            parser = _Parser(_tokenize(text, js=True), js=True)
            self.programs[path] = (parser.parse_program(), True, [])
        elif low.endswith((".php", ".inc")) or (
                not low.endswith((".py", ".md", ".yml", ".yaml",
                                  ".sh", ".json", ".txt", ".css",
                                  ".csv", ".toml"))
                and ("<?php" in text or "<?=" in text)):
            # A Python/markdown file quoting PHP fixtures is not PHP;
            # parsing it as PHP is slow and invents hits.
            php_text, scripts = _extract_php(text)
            parser = _Parser(_tokenize(php_text, js=False), js=False)
            script_programs = []
            for script in scripts:
                sp = _Parser(_tokenize(script, js=True), js=True)
                script_programs.append(sp.parse_program())
            self.programs[path] = (parser.parse_program(), False,
                                   script_programs)
        elif low.endswith((".html", ".htm")):
            scripts = _extract_scripts(text)
            script_programs = []
            for script in scripts:
                sp = _Parser(_tokenize(script, js=True), js=True)
                script_programs.append(sp.parse_program())
            self.programs[path] = ([], True, script_programs)
        else:
            self.legacy[path] = text

    def add_hit(self, path, line, sink, origins):
        added = self.added.get(path)
        source_line = origins.line or line
        source_path = getattr(origins, "path", None) or path
        source_added = self.added.get(source_path)
        if added is not None and line not in added and not (
                source_added is not None
                and source_line in source_added) and not (
                source_path == path and source_line in added):
            return
        key = (path, line, sink)
        if key in self._hit_keys:
            return
        self._hit_keys.add(key)
        self.hits.append({"path": path, "line": line, "sink": sink,
                          "source_line": source_line,
                          "source_path": source_path})

    # -- summaries --
    def _collect_decls(self, stmts, path, in_class=False):
        for stmt in stmts:
            kind = stmt["kind"]
            if kind == "funcdecl":
                self._decl_nodes.append((path, stmt["node"], in_class))
                self._collect_decls(stmt["node"][3], path)
            elif kind == "classdecl":
                for method in stmt["methods"]:
                    self._decl_nodes.append((path, method["node"], True))
                    self._collect_decls(method["node"][3], path)
                for prop in stmt["props"]:
                    pass
            else:
                for key in ("body", "else", "finally"):
                    if isinstance(stmt.get(key), list):
                        self._collect_decls(stmt[key], path)
                for _cond, body in stmt.get("branches", []):
                    self._collect_decls(body, path)
                for _cond, body in stmt.get("cases", []):
                    self._collect_decls(body, path)
                for _var, body in stmt.get("catches", []):
                    self._collect_decls(body, path)

    def build_summaries(self):
        for path, (stmts, _js, scripts) in self.programs.items():
            self._collect_decls(stmts, path)
            for script in scripts:
                self._collect_decls(script, path)
        for _round in range(4):
            changed = False
            for path, node, is_method in self._decl_nodes:
                summary = self._compute_summary(path, node, {})
                name = (node[4] or "").lower()
                if not name:
                    continue
                if is_method:
                    existing = self.methods.setdefault(name, [])
                    keys = [s.key() for s in existing]
                    if summary.key() not in keys:
                        # Replace a summary with the same params shape
                        # from an earlier round, else append.
                        replaced = False
                        for idx, old in enumerate(existing):
                            if [p["name"] for p in old.params] == \
                                    [p["name"] for p in summary.params]:
                                if old.key() != summary.key():
                                    existing[idx] = summary
                                    changed = True
                                replaced = True
                                break
                        if not replaced:
                            existing.append(summary)
                            changed = True
                else:
                    old = self.functions.get(name)
                    if old is None or old.key() != summary.key():
                        self.functions[name] = summary
                        changed = True
                    short = name.rsplit("\\", 1)[-1]
                    if short != name:
                        self.functions[short] = summary
            if not changed:
                break

    def _compute_summary(self, path, node, capture_env):
        _kind, _line, params, body, _name, use_vars, arrow = node
        summary = _Summary(params)
        summary.path = path
        env = {}
        for param in params:
            pname = param["name"]
            if isinstance(pname, tuple):
                continue  # destructured param: handled as unknown
            origins = Origins({"param:" + pname}, _line)
            if _is_sensitive_name(pname):
                origins = origins.union(_tainted(_line))
            env[pname] = [origins, _line, None, None]
        for var_name, _by_ref in use_vars:
            if var_name in capture_env:
                env[var_name] = _env_copy({var_name:
                                           capture_env[var_name]})[var_name]
        ctx = _Ctx(self, path, record=False, summary=summary,
                   top_level=False)
        if arrow is not None:
            ctx.return_origins = self.eval_expr(arrow, env, ctx)
            ctx.return_paths = self._expr_paths(arrow, env, ctx)
        else:
            self.eval_stmts(body, env, ctx)
        summary.returns = ctx.return_origins
        summary.return_paths = ctx.return_paths
        # By-ref params and captures assigned in the body.
        for param in params:
            pname = param["name"]
            if isinstance(pname, str) and param.get("by_ref") \
                    and pname in env:
                summary.param_assign[pname] = env[pname][0]
        for var_name, by_ref in use_vars:
            if by_ref and var_name in env:
                summary.global_assign[var_name] = env[var_name][0]
        return summary

    def closure_summary(self, path, node, env):
        return self._compute_summary(path, node, env)

    # -- seed (cross-file top-level taint, fixpoint) --
    def build_seed(self, initial=None):
        if initial:
            for name, value in initial.items():
                line = value[0] if isinstance(value, tuple) else 1
                self.seed[name] = _tainted(line)
        for _round in range(6):
            changed = False
            collected = {}
            for path, (stmts, js, scripts) in self.programs.items():
                for program, is_js in [(stmts, js)] + \
                        [(s, True) for s in scripts]:
                    env = self._seed_env()
                    ctx = _Ctx(self, path, record=False, top_level=True)
                    self.eval_stmts(program, env, ctx)
                    for name, origins in ctx.assigned.items():
                        prev = collected.get(name)
                        collected[name] = origins if prev is None \
                            else prev.union(origins)
            for name, origins in collected.items():
                if name.endswith("\0elemonly"):
                    if name not in self.seed:
                        self.seed[name] = Origins(line=1)
                        changed = True
                elif _is_proven(origins):
                    old = self.seed.get(name)
                    merged = origins if old is None \
                        else old.union(origins)
                    if old is None or set(merged) != set(old):
                        self.seed[name] = merged
                        changed = True
                elif "\0" in name and name not in self.seed:
                    # Clean element path: a safe sibling field of a
                    # tainted container, proven clean cross-file.
                    # A proven assignment to the same path in any
                    # file wins because it is collected above first.
                    self.seed[name] = Origins(line=origins.line or 1)
                    changed = True
            if not changed:
                break

    def _seed_env(self):
        return {name: [origins.copy(), origins.line or 1, None,
                       True if name.endswith("\0elemonly") else None]
                for name, origins in self.seed.items()}

    # -- scanning --
    def scan(self):
        for path, (stmts, js, scripts) in self.programs.items():
            for program in [stmts] + scripts:
                env = self._seed_env()
                ctx = _Ctx(self, path, record=True, top_level=True)
                self.eval_stmts(program, env, ctx)
        for path, text in self.legacy.items():
            self.hits.extend(_legacy_scan(path, text,
                                          self.added.get(path),
                                          set(self.seed)))
        # Dedupe legacy hits against recorded ones.
        seen, out = set(), []
        for hit in self.hits:
            key = (hit["path"], hit["line"], hit["sink"])
            if key not in seen:
                seen.add(key)
                out.append(hit)
        self.hits = out
        return self.hits

    def run(self):
        self.build_summaries()
        self.build_seed()
        return self.scan()

    # -- statement evaluation --
    def eval_stmts(self, stmts, env, ctx):
        for stmt in stmts:
            self.eval_stmt(stmt, env, ctx)
        return env

    def eval_stmt(self, stmt, env, ctx):
        kind, line = stmt["kind"], stmt["line"]
        if kind == "expr":
            self.eval_expr(stmt["expr"], env, ctx)
        elif kind == "echo":
            origins = Origins()
            for expr in stmt["exprs"]:
                origins = origins.union(self.eval_expr(expr, env, ctx))
            ctx.hit(line, "screen", origins)
        elif kind == "return":
            if stmt["expr"] is not None:
                origins = self.eval_expr(stmt["expr"], env, ctx)
                ctx.return_origins = ctx.return_origins.union(origins)
                for rel, path_origins in self._expr_paths(
                        stmt["expr"], env, ctx).items():
                    prev = ctx.return_paths.get(rel)
                    ctx.return_paths[rel] = path_origins \
                        if prev is None else prev.union(path_origins)
                sink = None
                for name, pat in PATH_SINKS:
                    if pat.search(ctx.path):
                        sink = name
                        break
                if sink:
                    # Inside a function, returning a container is
                    # decided at the call site through the summary;
                    # returning a proven secret scalar in a public
                    # path is a leak at the definition.
                    hit_origins = Origins(
                        {"*"} if "*" in origins else set(),
                        origins.line) if ctx.summary is not None \
                        else origins
                    ctx.hit(line, sink, hit_origins)
        elif kind == "throw":
            origins = self.eval_expr(stmt["expr"], env, ctx)
            ctx.hit(line, "log", origins)
        elif kind == "block":
            self.eval_stmts(stmt["body"], env, ctx)
        elif kind == "if":
            branch_envs = []
            for cond, body in stmt["branches"]:
                self.eval_expr(cond, env, ctx)
                benv = _env_copy(env)
                self.eval_stmts(body, benv, ctx)
                branch_envs.append(benv)
            if stmt.get("else") is not None:
                benv = _env_copy(env)
                self.eval_stmts(stmt["else"], benv, ctx)
                branch_envs.append(benv)
            else:
                branch_envs.append(_env_copy(env))
            merged = _env_merge(branch_envs)
            env.clear()
            env.update(merged)
        elif kind == "loop":
            for expr in stmt.get("exprs", []):
                if isinstance(expr, dict):
                    self.eval_stmt(expr, env, ctx)
                elif expr is not None:
                    self.eval_expr(expr, env, ctx)
            benv = _env_copy(env)
            self.eval_stmts(stmt["body"], benv, ctx)
            # Body may run again with its own assignments: one more pass.
            self.eval_stmts(stmt["body"], benv, ctx)
            merged = _env_merge([env, benv]) if not stmt.get("do") \
                else benv
            env.clear()
            env.update(merged)
        elif kind == "foreach":
            source_origins = self.eval_expr(stmt["source"], env, ctx)
            benv = _env_copy(env)
            for target in (stmt.get("key"), stmt.get("value")):
                if target is not None:
                    self._assign_target(
                        target, _containerize(source_origins), None,
                        benv, ctx, line)
            if stmt["source"][0] in ("var", "ident"):
                for target, suffix in ((stmt.get("key"), "\0keys"),
                                       (stmt.get("value"),
                                        "\0values")):
                    if target is not None and target[0] in (
                            "var", "ident") and target[2] in benv:
                        entry = env.get(stmt["source"][2] + suffix)
                        if entry and entry[3] is not None:
                            benv[target[2]][3] = entry[3]
            if stmt["source"][0] in ("array", "object"):
                for target, index in ((stmt.get("key"), 0),
                                      (stmt.get("value"), 1)):
                    if target is not None and target[0] in (
                            "var", "ident"):
                        values = []
                        for item in stmt["source"][2]:
                            part = item[index]
                            if part is None:
                                values = None
                                break
                            part_values = self._literal_values(part, env)
                            if part_values is None:
                                values = None
                                break
                            values.extend(part_values)
                        if values is not None and target[2] in benv:
                            benv[target[2]][3] = tuple(values)
            self.eval_stmts(stmt["body"], benv, ctx)
            self.eval_stmts(stmt["body"], benv, ctx)
            merged = _env_merge([env, benv])
            env.clear()
            env.update(merged)
        elif kind == "switch":
            self.eval_expr(stmt["expr"], env, ctx)
            branch_envs = [_env_copy(env)]
            for cond, body in stmt["cases"]:
                if cond is not None:
                    self.eval_expr(cond, env, ctx)
                benv = _env_copy(env)
                self.eval_stmts(body, benv, ctx)
                branch_envs.append(benv)
            merged = _env_merge(branch_envs)
            env.clear()
            env.update(merged)
        elif kind == "try":
            branch_envs = []
            benv = _env_copy(env)
            self.eval_stmts(stmt["body"], benv, ctx)
            branch_envs.append(benv)
            for var_name, body in stmt["catches"]:
                cenv = _env_copy(env)
                if var_name:
                    name = var_name if var_name.startswith("$") \
                        else "$" + var_name if not ctx.path.endswith(
                            (".js", ".mjs", ".ts")) else var_name
                    cenv[name] = [Origins(), line, None, None]
                self.eval_stmts(body, cenv, ctx)
                branch_envs.append(cenv)
            merged = _env_merge(branch_envs)
            env.clear()
            env.update(merged)
            if stmt.get("finally"):
                self.eval_stmts(stmt["finally"], env, ctx)
        elif kind == "funcdecl":
            node = stmt["node"]
            summary = self._compute_summary(ctx.path, node, env)
            name = (node[4] or "").lower()
            if name and ctx.summary is None and ctx.record:
                # Proven leaks inside the body are reported once, at
                # the definition, matching the old line scan.
                for hit_line, sink in summary.unconditional:
                    self.add_hit(ctx.path, hit_line, sink,
                                 _tainted(hit_line))
            if name:
                if name not in self.functions:
                    self.functions[name] = summary
        elif kind == "classdecl":
            for prop in stmt["props"]:
                prop_env = _env_copy(env)
                if prop.get("kind") == "decl":
                    # JS class field / PHP property default:
                    # class A { v = supplierCost; } then a.v must
                    # carry the field taint to any later sink.
                    for target, init in prop.get("decls", []):
                        if init is None:
                            continue
                        origins = self.eval_expr(init, prop_env,
                                                 ctx.child())
                        self._assign_target(target, origins, init,
                                            prop_env, ctx.child(),
                                            prop["line"])
                        if origins and _is_proven(origins) \
                                and target[0] in ("var", "ident"):
                            field = _bare(target[2])
                            old = self.prop_taint.get(field)
                            self.prop_taint[field] = origins.copy() \
                                if old is None else old.union(origins)
                else:
                    self.eval_stmt(prop, prop_env, ctx.child())
            for method in stmt["methods"]:
                node = method["node"]
                summary = self._compute_summary(ctx.path, node, env)
                if ctx.summary is None and ctx.record:
                    for hit_line, sink in summary.unconditional:
                        self.add_hit(ctx.path, hit_line, sink,
                                     _tainted(hit_line))
                mname = (node[4] or "").lower()
                if mname and mname not in self.methods:
                    self.methods[mname] = [summary]
        elif kind == "global":
            for name in stmt["names"]:
                ctx.globals_declared.add(name)
                if name in self.seed:
                    env[name] = [self.seed[name].copy(),
                                 self.seed[name].line or 1, None, None]
        elif kind == "decl":
            for target, init in stmt["decls"]:
                if init is not None:
                    origins = self.eval_expr(init, env, ctx)
                    self._assign_target(target, origins, init, env, ctx,
                                        line)
                elif target[0] in ("var", "ident"):
                    env.setdefault(target[2],
                                   [Origins(), line, None, None])
        else:
            pass

    # -- assignment targets --
    # -- container element paths --
    # Env keys for elements are root + "\0" + segment joined by "\0",
    # at any depth, for array keys and property names alike.  The
    # same keys flow into the cross-file seed, so an element tainted
    # in one file fails when sunk in another.
    def _access_path(self, node, env):
        """(root, [segment, ...]) for a literal access chain, else
        None.  Root is a variable name, $this, or Class::$prop."""
        segments = []
        cur = node
        while cur[0] == "access":
            _k, _l, base, key, prop = cur[:5]
            if prop is not None:
                if prop.startswith("\0"):
                    return None
                if base[0] == "ident" and not segments \
                        and len(cur) > 5 and cur[5] == "::":
                    return (base[2] + "::$" + prop, [])
                segments.append(prop)
            elif key is not None:
                if key[0] in ("str", "num") and key[2] is not None:
                    segments.append(str(key[2]))
                elif key[0] == "ident":
                    # PHP bareword key / JS shorthand name: a field
                    # name unless a literal value is known.
                    values = self._literal_values(key, env)
                    segments.append(values[0] if values
                                    and len(values) == 1 else key[2])
                else:
                    values = self._literal_values(key, env)
                    if not values or len(values) != 1:
                        return None
                    segments.append(values[0])
            else:
                return None
            cur = base
        if cur[0] in ("var", "ident"):
            return (cur[2], list(reversed(segments)))
        return None

    @staticmethod
    def _path_key(root, segments):
        return root + "".join("\0" + str(seg) for seg in segments)

    def _record_assigned(self, ctx, key, origins):
        root = key.split("\0", 1)[0]
        if ctx.top_level or root in ctx.globals_declared \
                or root == "$GLOBALS":
            prev = ctx.assigned.get(key)
            ctx.assigned[key] = origins if prev is None \
                else prev.union(origins)

    def _clear_subtree(self, env, path_key):
        prefix = path_key + "\0"
        for key in [k for k in env if k.startswith(prefix)]:
            del env[key]

    def _set_path(self, env, ctx, root, segments, origins, line,
                  compound=False, literal=None):
        """Assign origins at root[segments...], tainting every
        ancestor as an element-secret container and recording the
        exact element path for same-file and cross-file reads."""
        path_key = self._path_key(root, segments)
        if not compound:
            self._clear_subtree(env, path_key)
        old = env.get(path_key)
        new_origins = origins.union(old[0]) if compound and old \
            else origins
        env[path_key] = [new_origins.copy(), line, None,
                         literal if literal is not None
                         else old[3] if old and compound else None]
        self._record_assigned(ctx, path_key, new_origins)
        # Ancestors, root first.
        for i in range(len(segments)):
            ancestor = self._path_key(root, segments[:i])
            if origins:
                a_old = env.get(ancestor)
                merged = _containerize(origins, element=True).union(
                    a_old[0]) if a_old else _containerize(
                        origins, element=True)
                env[ancestor] = [merged.copy(),
                                 a_old[1] if a_old else line,
                                 a_old[2] if a_old else None,
                                 a_old[3] if a_old else None]
                self._record_assigned(ctx, ancestor, merged)
                if i == 0 and a_old is None:
                    env[root + "\0elemonly"] = [Origins(), line, None,
                                                True]
                    self._record_assigned(ctx, root + "\0elemonly",
                                          Origins())
        if not origins:
            # Clean overwrite of the last tainted element clears the
            # element-secret container taint (minor false positive
            # in repair 9).  Whole-payload ':c' taint remains.
            prefix = root + "\0"
            still = any(
                any(not o.endswith((":c", ":e")) for o in entry[0])
                and not key.endswith(
                    ("\0keys", "\0values", "\0elemonly"))
                for key, entry in env.items()
                if key.startswith(prefix))
            if not still:
                for i in range(len(segments)):
                    ancestor = self._path_key(root, segments[:i])
                    if ancestor in env:
                        env[ancestor][0] = Origins(
                            {o for o in env[ancestor][0]
                             if not o.endswith(":e")},
                            env[ancestor][0].line)
        # $GLOBALS['x'] is $x.
        if root == "$GLOBALS" and segments:
            var_name = "$" + segments[0]
            if len(segments) == 1:
                env[var_name] = [new_origins.copy(), line, None, None]
                self._record_assigned(ctx, var_name, new_origins)
                if ctx.summary is not None:
                    ctx.summary.global_assign[var_name] = new_origins
            if ctx.summary is not None:
                ctx.summary.global_assign[path_key] = new_origins
        if root in ctx.globals_declared and ctx.summary is not None:
            ctx.summary.global_assign[path_key] = new_origins
        if segments and segments[-1] in ("Body", "AltBody", "Subject") \
                and origins and _is_proven(origins):
            self.prop_taint["mail:" + segments[-1]] = origins.copy()
        # $this property paths, for cross-method reads.
        if root in ("$this", "this") and segments:
            for i in range(1, len(segments) + 1):
                prop_path = "\0".join(segments[:i])
                path_origins = origins if i == len(segments) \
                    else _containerize(origins, element=True)
                if path_origins and _is_proven(path_origins):
                    old_p = self.prop_taint.get(prop_path)
                    self.prop_taint[prop_path] = path_origins.copy() \
                        if old_p is None else old_p.union(path_origins)
                if path_origins and ctx.summary is not None:
                    prev = ctx.summary.prop_assign.get(prop_path)
                    ctx.summary.prop_assign[prop_path] = path_origins \
                        if prev is None else prev.union(path_origins)
        return new_origins

    def _set_structure(self, env, ctx, root, segments, rhs_node, line):
        """Record element paths carried by an assigned value: array
        literal structure, a copied container subtree, or a known
        function return shape."""
        if rhs_node is None:
            return
        if rhs_node[0] in ("array", "object"):
            items = ctx.array_item_origins.get(id(rhs_node))
            if items is None:
                return
            for idx, (key_literal, value_origins, value_node) \
                    in enumerate(items):
                segment = key_literal if key_literal is not None \
                    else str(idx)
                child = segments + [segment]
                self._set_path(
                    env, ctx, root, child, value_origins, line,
                    literal=value_node[2] if value_node is not None
                    and value_node[0] == "str" and not value_node[3]
                    else None)
                self._set_structure(env, ctx, root, child, value_node,
                                    line)
            return
        if rhs_node[0] == "call":
            paths = ctx.call_paths.get(id(rhs_node))
            if paths:
                for rel, path_origins in paths.items():
                    self._set_path(env, ctx, root,
                                   segments + list(rel), path_origins,
                                   line)
            return
        if rhs_node[0] in ("var", "ident", "access"):
            source = self._access_path(rhs_node, env)
            if source is None:
                return
            source_key = self._path_key(*source)
            target_key = self._path_key(root, segments)
            prefix = source_key + "\0"
            for key in list(env):
                if key.startswith(prefix) and not key.endswith(
                        "\0elemonly"):
                    suffix = key[len(prefix):]
                    entry = env[key]
                    env[target_key + "\0" + suffix] = [
                        entry[0].copy(), entry[1], entry[2], entry[3]]
                    self._record_assigned(
                        ctx, target_key + "\0" + suffix, entry[0])
            return
        if rhs_node[0] == "ternary":
            for branch in rhs_node[3:]:
                if branch is not None:
                    self._set_structure(env, ctx, root, segments,
                                        branch, line)

    def _expr_paths(self, node, env, ctx):
        """Element paths carried by a returned expression, relative
        to the return value: {segment tuple: Origins}."""
        paths = {}
        if node is None:
            return paths
        if node[0] in ("array", "object"):
            items = ctx.array_item_origins.get(id(node)) or []
            for idx, (key_literal, value_origins, value_node) \
                    in enumerate(items):
                segment = key_literal if key_literal is not None \
                    else str(idx)
                paths[(segment,)] = value_origins
                for rel, sub in self._expr_paths(value_node, env,
                                                 ctx).items():
                    paths[(segment,) + rel] = sub
            return paths
        if node[0] == "call":
            return dict(ctx.call_paths.get(id(node)) or {})
        if node[0] in ("var", "ident", "access"):
            source = self._access_path(node, env)
            if source is None:
                return paths
            source_key = self._path_key(*source)
            prefix = source_key + "\0"
            for key, entry in env.items():
                if key.startswith(prefix) and not key.endswith(
                        ("\0keys", "\0values", "\0elemonly")):
                    rel = tuple(key[len(prefix):].split("\0"))
                    paths[rel] = entry[0].copy()
            return paths
        if node[0] == "ternary":
            for branch in node[3:]:
                if branch is not None:
                    for rel, sub in self._expr_paths(branch, env,
                                                     ctx).items():
                        prev = paths.get(rel)
                        paths[rel] = sub if prev is None \
                            else prev.union(sub)
        return paths

    def _assign_target(self, target, origins, rhs_node, env, ctx, line,
                       compound=False):
        kind = target[0]
        if kind in ("var", "ident"):
            name = target[2]
            if name in ("location", "cookie"):
                ctx.hit(line, "screen", origins)
            old = env.get(name)
            new_origins = origins.union(old[0]) if compound and old \
                else origins
            if not compound and _is_whole_name(name) \
                    and rhs_node is not None \
                    and self._payload_like(rhs_node):
                # $supplier_response = supplier_fetch(); a whole
                # payload variable filled from an unknown source
                # stays a tainted container (safe fields still pass).
                new_origins = new_origins.union(
                    _tainted(line, container=True))
            summary, literal = None, None
            if rhs_node is not None:
                summary, literal = self._value_meta(rhs_node, env, ctx)
            if not compound:
                self._clear_subtree(env, name)
            env[name] = [new_origins.copy(), line, summary, literal]
            if not compound:
                self._set_structure(env, ctx, name, [], rhs_node, line)
                if rhs_node is not None and rhs_node[0] in (
                        "array", "object"):
                    # Known structure: array_push slots are exact.
                    env[name + "\0arraylit"] = [Origins(), line, None,
                                                True]
            if rhs_node is not None and rhs_node[0] in ("array",
                                                       "object"):
                for suffix, index in (("\0keys", 0), ("\0values", 1)):
                    values = []
                    for idx, item in enumerate(rhs_node[2]):
                        part = item[index]
                        if part is None:
                            if index == 0:
                                values.append(str(idx))
                                continue
                            values = None
                            break
                        part_values = self._literal_values(part, env)
                        if part_values is None:
                            values = None
                            break
                        values.extend(part_values)
                    if values is not None:
                        env[name + suffix] = [Origins(), line, None,
                                              tuple(values)]
            if ctx.top_level or name in ctx.globals_declared:
                prev = ctx.assigned.get(name)
                ctx.assigned[name] = new_origins if prev is None \
                    else prev.union(new_origins)
            if ctx.summary is not None and name in ctx.globals_declared:
                prev = ctx.summary.global_assign.get(name)
                ctx.summary.global_assign[name] = new_origins \
                    if prev is None else prev.union(new_origins)
            # Aliases (reference assignment) move together.
            for alias in list(env.get("\0alias:" + name, [None, None, None, None])[3]
                              or []):
                if alias != name:
                    env[alias] = [new_origins.copy(), line, summary,
                                  literal]
                    if not compound:
                        self._clear_subtree(env, alias)
                        self._set_structure(env, ctx, alias, [],
                                            rhs_node, line)
            return new_origins
        if kind == "access":
            _k, _l, base, key, prop = target[:5]
            if key is not None:
                self.eval_expr(key, env, ctx)
            key_literal = key[2] if key is not None \
                and key[0] == "str" else None
            if prop in ("innerHTML", "textContent", "innerText",
                        "outerHTML", "outerText", "srcdoc",
                        "value", "cookie", "title") or \
                    key_literal in ("innerHTML", "textContent",
                                    "innerText", "outerHTML",
                                    "outerText", "srcdoc",
                                    "value", "cookie", "title"):
                # Includes document.title = <secret> (browser chrome
                # and history) and element title tooltips.
                ctx.hit(line, "screen", origins)
            _path = self._access_path(target, env)
            if _path is not None:
                _root, _segs = _path
                if "dataset" in _segs or (
                        _segs and _segs[-1] == "href" and _root in
                        ("location", "window")) or (
                        _root == "document" and _segs[:1] == ["cookie"]):
                    ctx.hit(line, "screen", origins)
            path = self._access_path(target, env)
            if path is not None:
                root, segments = path
                self._set_path(
                    env, ctx, root, segments, origins, line, compound,
                    literal=rhs_node[2] if rhs_node is not None
                    and rhs_node[0] == "str" and not rhs_node[3]
                    else None)
                if not compound:
                    self._set_structure(env, ctx, root, segments,
                                        rhs_node, line)
                for alias in list(env.get(
                        "\0alias:" + root,
                        [None, None, None, None])[3] or []):
                    if alias != root:
                        self._set_path(env, ctx, alias, segments,
                                       origins, line, compound)
                        if not compound:
                            self._set_structure(env, ctx, alias,
                                                segments, rhs_node, line)
                return origins
            # Dynamic segment: the root container holds the secret in
            # an unknown element.
            root_node = base
            while root_node[0] == "access":
                root_node = root_node[2]
            if root_node[0] in ("var", "ident") and origins:
                name = root_node[2]
                old = env.get(name)
                merged = _containerize(origins, element=True).union(
                    old[0]) if old else _containerize(origins,
                                                      element=True)
                env[name] = [merged.copy(), old[1] if old else line,
                             old[2] if old else None,
                             old[3] if old else None]
                self._record_assigned(ctx, name, merged)
                if name == "$this" and ctx.summary is not None:
                    prev = ctx.summary.prop_assign.get("\0dynamic")
                    ctx.summary.prop_assign["\0dynamic"] = origins \
                        if prev is None else prev.union(origins)
            return origins
        if kind in ("array", "object"):
            items = target[2]
            rhs_items = rhs_node[2] if rhs_node is not None \
                and rhs_node[0] == "array" else None
            for idx, (key_node, value_target) in enumerate(items):
                if value_target is None:
                    continue
                # Destructuring from a container variable: the exact
                # element origin recorded for that key/index (same
                # file, cross-file seed, or nested) decides; a safe
                # sibling element stays clean.
                seg = None
                if key_node is not None and key_node[0] in ("str", "ident", "num"):
                    seg = str(key_node[2])
                elif key_node is None:
                    seg = str(idx)
                    if kind == "object" and value_target[0] in (
                            "var", "ident"):
                        seg = value_target[2]
                elem_node = None
                exact = None
                if seg is not None and rhs_node is not None and \
                        rhs_node[0] in ("var", "ident", "access"):
                    src = self._access_path(rhs_node, env)
                    if src is not None:
                        entry = env.get(self._path_key(
                            src[0], src[1] + [seg]))
                        if entry is not None:
                            exact = entry[0].copy()
                        elem_node = ("access", line, rhs_node,
                                     ("str", line, seg, []), None)
                    if exact is None and rhs_node[0] in ("var", "ident"):
                        seed_entry = self.seed.get(self._path_key(
                            rhs_node[2], [seg]))
                        if seed_entry is not None:
                            exact = seed_entry.copy()
                if exact is not None:
                    elem_origins = exact
                elif rhs_items is not None and idx < len(rhs_items):
                    elem_origins = self.eval_expr(rhs_items[idx][1], env,
                                                  ctx)
                elif key_node is not None and key_node[0] == "str" \
                        and _literal_sensitive(key_node[2]):
                    elem_origins = _tainted(line)
                elif key_node is not None and key_node[0] == "str" \
                        and rhs_node is not None \
                        and rhs_node[0] in ("var", "ident", "access"):
                    # Keyed destructuring of a payload with a safe key.
                    elem_origins = Origins()
                elif key_node is not None and key_node[0] == "ident" \
                        and _is_sensitive_name(key_node[2]):
                    elem_origins = _tainted(line)
                elif kind == "object" and key_node is None \
                        and value_target[0] in ("var", "ident") \
                        and not _is_sensitive_name(value_target[2]) \
                        and not _is_whole_name(value_target[2]):
                    # JS shorthand destructuring {name} = payload:
                    # keyed by the target name, safe name is clean.
                    elem_origins = Origins()
                else:
                    elem_origins = origins
                nested = elem_node
                if nested is None and rhs_items is not None \
                        and idx < len(rhs_items):
                    nested = rhs_items[idx][1]
                self._assign_target(value_target, elem_origins, nested,
                                    env, ctx, line, compound)
            return origins
        if kind == "ref":
            return self._assign_target(target[2], origins, rhs_node, env,
                                       ctx, line, compound)
        if kind == "dynamic":
            # $$name = <secret> taints an unknown variable in scope.
            if origins:
                env["\0extract"] = [origins.copy(), line, None, None]
            return origins
        # Unknown target shape: still visit sub-expressions.
        self._eval_children(target, env, ctx)
        return origins

    def _payload_like(self, node):
        kind = node[0]
        if kind == "call":
            func = node[2]
            if func[0] == "ident":
                name = func[2].lower().rsplit("\\", 1)[-1]
                if name in _SAFE_CALLS or name.startswith(
                        ("redact", "mask")):
                    return False
                if name in _META_GETTERS or name in _OPTION_GETTERS:
                    return False
            return True
        if kind in ("access", "new", "match"):
            return True
        if kind in ("var", "ident"):
            return _is_whole_name(node[2])
        if kind == "ternary":
            return any(self._payload_like(n) for n in node[3:]
                       if n is not None)
        return False

    def _literal_values(self, node, env):
        """Possible string literal values of an expression, or None
        when unknown.  Used for dynamic keys: a key proven to be a
        safe field name does not select a secret."""
        if node is None:
            return None
        if node[0] == "str" and node[2] is not None and not node[3]:
            return [node[2]]
        if node[0] in ("var", "ident"):
            entry = env.get(node[2])
            if entry and entry[3] is not None:
                return list(entry[3]) if isinstance(entry[3], tuple) \
                    else [entry[3]]
            return None
        if node[0] == "binary" and node[2] == ".":
            left = self._literal_values(node[3], env)
            right = self._literal_values(node[4], env)
            if left is not None and right is not None:
                return [a + b for a in left for b in right]
            return None
        if node[0] == "ternary":
            values = []
            for branch in node[3:]:
                if branch is None:
                    continue
                branch_values = self._literal_values(branch, env)
                if branch_values is None:
                    return None
                values.extend(branch_values)
            return values
        return None

    def _value_meta(self, node, env, ctx):
        """Summary / literal carried by an assigned value, if known."""
        if node[0] == "closure":
            return self.closure_summary(ctx.path, node, env), None
        if node[0] in ("var", "ident"):
            entry = env.get(node[2])
            if entry:
                return entry[2], entry[3]
        if node[0] == "str" and node[2] is not None and not node[3]:
            return None, node[2]
        if node[0] == "array" and len(node[2]) == 2:
            # Callable array: [$obj, 'method'] / ['Class', 'method'].
            second = node[2][1][1]
            if second[0] == "str" and second[2]:
                return ("method", second[2].lower()), None
        if node[0] == "call" and node[3] and node[3][0][0] == "...":
            func = node[2]
            if func[0] == "ident":
                return ("func", func[2].lower().rsplit("\\", 1)[-1]), None
            if func[0] == "access" and func[4]:
                return ("method", func[4].lower()), None
        return None, None

    # -- expression evaluation --
    def _eval_children(self, node, env, ctx):
        origins = Origins()
        if isinstance(node, tuple):
            for part in node[2:]:
                if isinstance(part, tuple):
                    origins = origins.union(
                        self.eval_expr(part, env, ctx))
                elif isinstance(part, list):
                    for item in part:
                        if isinstance(item, tuple):
                            origins = origins.union(
                                self._eval_children(item, env, ctx))
        return origins

    def _var_origins(self, name, env, ctx, line):
        origins = Origins()
        entry = env.get(name)
        if entry:
            origins = origins.union(entry[0])
        if _is_sensitive_name(name):
            origins = origins.union(_tainted(line))
        elif entry is None and (_is_whole_name(name)
                                or name in _SUPERGLOBALS):
            origins = origins.union(_tainted(line, container=True))
        extract = env.get("\0extract")
        if extract:
            origins = origins.union(extract[0])
        return origins

    def eval_expr(self, node, env, ctx):
        origins = self._eval_expr(node, env, ctx)
        if origins and origins.path is None and _is_proven(origins):
            origins = Origins(origins, origins.line, ctx.path)
        return origins

    def _eval_expr(self, node, env, ctx):
        if node is None:
            return Origins()
        kind, line = node[0], node[1]
        if kind == "num" or kind == "unknown":
            return Origins()
        if kind in ("var", "ident"):
            name = node[2]
            if kind == "ident" and name.lower() in (
                    "true", "false", "null", "undefined", "nan",
                    "infinity", "this", "self", "parent", "static"):
                return Origins()
            origins = self._var_origins(name, env, ctx, line)
            const = self.const_taint.get(name)
            if const:
                origins = origins.union(const)
            return origins
        if kind == "str":
            origins = Origins()
            for interp in node[3]:
                origins = origins.union(
                    _scalarize(self.eval_expr(interp, env, ctx)))
            if len(node) > 4 and node[4] == "backtick":
                # PHP backtick execution runs a shell command with
                # the secret in it, like the shell-exec sinks.
                ctx.hit(line, "log", origins)
            return origins
        if kind in ("array", "object"):
            origins = Origins()
            item_origins = []
            for key_node, value_node in node[2]:
                value_origins = Origins()
                if value_node is not None:
                    value_origins = self.eval_expr(value_node, env, ctx)
                key_literal = None
                if key_node is not None:
                    if key_node[0] == "str":
                        key_literal = key_node[2]
                        if _literal_sensitive(key_literal, broad=True):
                            origins = origins.union(_tainted(line))
                    elif key_node[0] == "ident":
                        key_literal = key_node[2]
                        if _is_sensitive_name(key_literal):
                            origins = origins.union(_tainted(line))
                    else:
                        origins = origins.union(
                            self.eval_expr(key_node, env, ctx))
                    if key_literal and _TOOL_KEY.match(key_literal):
                        ctx.hit(line, "language-model-tool",
                                value_origins)
                origins = origins.union(value_origins)
                element_origins = value_origins
                if key_literal is not None and (
                        _literal_sensitive(key_literal, broad=True)
                        or _is_sensitive_name(key_literal)):
                    # A sensitive field name taints that element.
                    element_origins = element_origins.union(
                        _tainted(line))
                item_origins.append((key_literal, element_origins,
                                     value_node))
            ctx.array_item_origins[id(node)] = item_origins
            return _containerize(origins, element=True)
        if kind == "access":
            return self._eval_access(node, env, ctx)
        if kind == "call":
            return self._eval_call(node, env, ctx)
        if kind == "assign":
            _k, _l, target, op, rhs = node
            rhs_origins = self.eval_expr(rhs, env, ctx)
            if op == "=" and rhs[0] == "ref" and target[0] == "var" \
                    and rhs[2][0] == "var":
                # Reference alias: both names move together.
                for a, b in ((target[2], rhs[2][2]),
                             (rhs[2][2], target[2])):
                    entry = env.get("\0alias:" + a)
                    aliases = set(entry[3]) if entry and entry[3] else {a}
                    aliases.add(b)
                    env["\0alias:" + a] = [Origins(), line, None,
                                           aliases]
            compound = op != "="
            if compound and target[0] in ("var", "ident"):
                old = env.get(target[2])
                if old:
                    rhs_origins = rhs_origins.union(old[0])
            result = self._assign_target(target, rhs_origins, rhs, env,
                                         ctx, line, compound)
            if target[0] == "access" and target[4] == "innerHTML":
                pass  # hit recorded in _assign_target
            return result
        if kind == "binary":
            _k, _l, op, left, right = node
            left_origins = self.eval_expr(left, env, ctx)
            right_origins = self.eval_expr(right, env, ctx)
            if op in ("==", "!=", "===", "!==", "<=>", "<", ">", "<=",
                      ">=", "&&", "||", "and", "or", "xor",
                      "instanceof", "in"):
                return Origins()  # boolean result; operands visited
            return _scalarize(left_origins.union(right_origins))
        if kind == "unary":
            origins = self.eval_expr(node[3], env, ctx) \
                if len(node) > 3 and node[3] is not None else Origins()
            if node[2] in ("!", "typeof", "void", "delete"):
                return Origins()
            return _scalarize(origins)
        if kind == "ternary":
            cond_origins = self.eval_expr(node[2], env, ctx)
            then_origins = self.eval_expr(node[3], env, ctx) \
                if node[3] is not None else cond_origins
            else_origins = self.eval_expr(node[4], env, ctx)
            return then_origins.union(else_origins)
        if kind == "cast":
            origins = self.eval_expr(node[3], env, ctx)
            if node[2] in ("bool", "boolean", "unset"):
                return Origins()  # (int) still discloses a numeric cost
            if node[2] in ("array", "object"):
                return _containerize(origins)
            return _scalarize(origins)
        if kind in ("spread", "ref", "clone", "yield"):
            origins = self.eval_expr(node[2], env, ctx) \
                if node[2] is not None else Origins()
            if kind == "yield":
                ctx.return_origins = ctx.return_origins.union(origins)
            return origins
        if kind == "dynamic":
            origins = self.eval_expr(node[2], env, ctx)
            return origins.union(_tainted(line))
        if kind == "closure":
            summary = self.closure_summary(ctx.path, node, env)
            if ctx.summary is None and ctx.record:
                for hit_line, sink in summary.unconditional:
                    self.add_hit(ctx.path, hit_line, sink,
                                 _tainted(hit_line))
            # A closure whose body returns a proven secret carries it.
            return Origins({"*"}) if _is_proven(summary.returns) \
                else Origins()
        if kind == "match":
            self.eval_expr(node[2], env, ctx)
            origins = Origins()
            for conds, expr in node[3]:
                for cond in conds or []:
                    self.eval_expr(cond, env, ctx)
                origins = origins.union(self.eval_expr(expr, env, ctx))
            return origins
        if kind == "new":
            _k, _l, class_node, args, methods = node
            origins = Origins()
            class_name = class_node[2] if class_node[0] == "ident" \
                else ""
            for _name, arg, _spread in args:
                if arg is not None:
                    origins = origins.union(
                        self.eval_expr(arg, env, ctx))
            for method in methods or []:
                summary = self._compute_summary(ctx.path, method["node"],
                                                env)
                if ctx.summary is None and ctx.record:
                    for hit_line, sink in summary.unconditional:
                        self.add_hit(ctx.path, hit_line, sink,
                                     _tainted(hit_line))
            for ctor_name in ("constructor", "__construct"):
                for summary in self.methods.get(ctor_name, []):
                    self._apply_summary(summary, args,
                                        [self.eval_expr(arg, env, ctx)
                                         if arg is not None else Origins()
                                         for _n, arg, _sp in args],
                                        env, ctx, line)
            if class_name.rsplit("\\", 1)[-1] == "WP_REST_Response":
                ctx.hit(line, "public-response", origins)
            if _is_sensitive_name(class_name):
                origins = origins.union(_tainted(line))
            return _containerize(origins)
        if kind == "print":
            origins = self.eval_expr(node[2], env, ctx)
            ctx.hit(line, "screen", origins)
            return Origins()
        if kind == "throwexpr":
            origins = self.eval_expr(node[2], env, ctx)
            ctx.hit(line, "log", origins)
            return Origins()
        if kind == "include":
            self.eval_expr(node[2], env, ctx)
            return Origins()
        return self._eval_children(node, env, ctx)

    def _eval_access(self, node, env, ctx):
        _k, line, base, key, prop = node[:5]
        if prop == "class":
            return Origins()
        # Literal chain at any depth: exact element path first.
        path = self._access_path(node, env)
        if path is not None:
            root, segments = path
            if any(_is_sensitive_name(seg) or seg in ("email", "phone")
                   for seg in segments) or (
                    segments and segments[-1] in (
                        "name", "display_name", "first_name",
                        "last_name", "full_name")
                    and re.search(r"customer|user|member",
                                  _bare(root), re.I)):
                self._eval_base_for_side_effects(base, env, ctx)
                return _tainted(line)
            if root in ("$this", "this"):
                return self._this_path_origins(segments, env, ctx, line)
            path_key = self._path_key(root, segments)
            entry = env.get(path_key)
            if entry is not None:
                origins = entry[0].copy()
                if root == "$GLOBALS" and len(segments) == 1:
                    var_entry = env.get("$" + segments[0])
                    if var_entry:
                        origins = origins.union(var_entry[0])
                return origins
            if root == "$GLOBALS" and len(segments) == 1:
                var_entry = env.get("$" + segments[0])
                origins = var_entry[0].copy() if var_entry else Origins()
                if _is_sensitive_name(segments[0]) \
                        or _is_whole_name(segments[0]):
                    origins = origins.union(_tainted(line))
                return origins
            if not segments:
                # Static property / class constant root.
                if "::" in root and _is_sensitive_name(
                        root.rsplit("::", 1)[-1].lstrip("$")):
                    return _tainted(line)
                entry = env.get(root)
                if entry is not None:
                    return entry[0].copy()
                seed_entry = self.seed.get(root)
                return seed_entry.copy() if seed_entry else Origins()
            return self._safe_field_origins(base, segments[-1], env, ctx)
        # Dynamic property: ->$var / ->{expr} can select a secret field.
        if prop == "\0dynamic":
            self.eval_expr(key, env, ctx)
            values = self._literal_values(key, env)
            if values is not None and values and all(
                    not _literal_sensitive(v, broad=True)
                    and v not in ("email", "phone") for v in values):
                return self._safe_field_origins(base, values[0], env,
                                                ctx)
            self._eval_base_for_side_effects(base, env, ctx)
            return _tainted(line)
        if prop is not None:
            if _is_sensitive_name(prop) or prop in ("email", "phone"):
                self._eval_base_for_side_effects(base, env, ctx)
                return _tainted(line)
            return self._safe_field_origins(base, prop, env, ctx)
        # Array access with a non-literal key.
        if key is not None:
            self.eval_expr(key, env, ctx)
            values = self._literal_values(key, env)
            if values is not None and values:
                if any(_literal_sensitive(v, broad=True)
                       for v in values):
                    return _tainted(line)
                return self._safe_field_origins(base, values[0], env,
                                                ctx)
            # Dynamic key into a whole payload / tainted container
            # can select the secret field.
            base_origins = self._container_origins(base, env, ctx)
            root_node = base
            while root_node[0] == "access":
                root_node = root_node[2]
            if root_node[0] in ("var", "ident") and (
                    _is_whole_name(root_node[2])
                    or _is_sensitive_name(root_node[2])
                    or root_node[2] in _SUPERGLOBALS):
                return _scalarize(base_origins).union(_tainted(line))
            return _scalarize(base_origins)
        return self._container_origins(base, env, ctx)

    def _this_path_origins(self, segments, env, ctx, line):
        prop_path = "\0".join(segments)
        origins = Origins({"prop:" + prop_path}, line)
        entry = env.get(self._path_key("$this", segments)) \
            or env.get(self._path_key("this", segments))
        if entry is not None:
            origins = origins.union(entry[0])
        for i in range(1, len(segments) + 1):
            prefix = "\0".join(segments[:i])
            proven = self.prop_taint.get(prefix)
            if proven and _is_proven(proven):
                origins = origins.union(
                    proven if i == len(segments)
                    else _scalarize(proven))
            if ctx.summary is not None:
                assigned = ctx.summary.prop_assign.get(prefix)
                if assigned:
                    origins = origins.union(
                        assigned if i == len(segments)
                        else _scalarize(assigned)
                        if any(o.endswith(":e") for o in assigned)
                        else Origins())
            if ctx.summary is not None:
                dynamic = ctx.summary.prop_assign.get("\0dynamic")
                if dynamic:
                    origins = origins.union(_scalarize(dynamic))
        return origins

    def _eval_base_for_side_effects(self, base, env, ctx):
        if base[0] in ("call", "assign", "ternary", "binary"):
            self.eval_expr(base, env, ctx)
        elif base[0] == "access":
            self._eval_access(base, env, ctx)

    def _container_origins(self, base, env, ctx):
        """Origins of a container being indexed / dereferenced."""
        if base[0] in ("var", "ident"):
            entry = env.get(base[2])
            if entry:
                origins = entry[0].copy()
            elif _is_whole_name(base[2]) or base[2] in _SUPERGLOBALS:
                origins = _tainted(base[1], container=True)
            elif _is_sensitive_name(base[2]):
                origins = _tainted(base[1])
            else:
                origins = Origins()
            extract = env.get("\0extract")
            if extract:
                origins = origins.union(extract[0])
            return origins
        if base[0] == "access":
            return self._eval_access(base, env, ctx)
        return self.eval_expr(base, env, ctx)

    def _safe_field_origins(self, base, field, env, ctx):
        """A safe-named field of a payload/container/parameter is
        clean unless that exact element was assigned a secret, the
        container is proven to hold a secret in some element
        (':e' origin), or the base is a proven secret scalar."""
        # Array/object literal base: read the named element directly.
        if base[0] in ("array", "object"):
            self.eval_expr(base, env, ctx)
            items = ctx.array_item_origins.get(id(base)) or []
            for idx, (key_literal, value_origins, _value_node) \
                    in enumerate(items):
                segment = key_literal if key_literal is not None \
                    else str(idx)
                if segment == str(field):
                    return value_origins.copy()
            return Origins()
        # Exact element path at any depth.
        base_path = self._access_path(base, env) \
            if base[0] in ("var", "ident", "access") else None
        if base_path is not None:
            root, segments = base_path
            if root in ("$this", "this"):
                return self._this_path_origins(segments + [str(field)],
                                               env, ctx, base[1])
            element = env.get(self._path_key(root,
                                             segments + [str(field)]))
            if element is not None:
                return element[0].copy()
        origins = self._container_origins(base, env, ctx)
        proven_prop = self.prop_taint.get(str(field))
        if proven_prop and _is_proven(proven_prop):
            # A class field or constructor this.<field> proven to
            # hold a secret taints <object>.<field> even when the
            # object variable itself carries no container taint
            # (const a = new A(); el.textContent = a.v).  An exact
            # clean element assignment was already returned above,
            # so a proven-clean sibling/overwrite still passes.
            # Property taint is keyed by field name across classes,
            # conservative by name like method summaries.
            return _tainted(base[1])
        kept = set()
        for origin in origins:
            if origin == "*":
                kept.add("*")
            elif origin.endswith(":e"):
                kept.add(origin[:-2])  # unknown field may hold it
        return Origins(kept, origins.line)

    def _map_origins(self, origins, arg_by_param, line):
        mapped = Origins(line=origins.line or line)
        for origin in origins:
            container = origin.endswith((":c", ":e"))
            base = origin[:-2] if container else origin
            if base == "*":
                mapped = mapped.union(
                    Origins({origin}, line) if container
                    else _tainted(line))
            elif base.startswith("keyparam:"):
                key_origins = arg_by_param.get("key:" + base[9:])
                mapped = mapped.union(
                    key_origins if key_origins is not None
                    else _tainted(line))
            elif base.startswith("param:"):
                arg_origins = arg_by_param.get(base[6:])
                if arg_origins:
                    mapped = mapped.union(
                        _containerize(arg_origins,
                                      element=origin.endswith(":e"))
                        if container else arg_origins)
            elif base.startswith("prop:"):
                prop_origins = self.prop_taint.get(base[5:]) \
                    or self._call_prop_origins.get(base[5:])
                if prop_origins and _is_proven(prop_origins):
                    mapped = mapped.union(
                        Origins({origin}, line) if container
                        else _tainted(line))
        return mapped

    def _apply_summary(self, summary, args, arg_origins, env, ctx, line,
                       node=None):
        """args: [(name, node, spread)]; arg_origins parallel list."""
        arg_by_param = {}
        positional = [(node, origins) for (name, node, _s), origins
                      in zip(args, arg_origins) if name is None]
        named = {name: origins for (name, _node, _s), origins
                 in zip(args, arg_origins) if name is not None}
        for idx, param in enumerate(summary.params):
            pname = param["name"]
            if not isinstance(pname, str):
                continue
            arg_node = None
            for (arg_name, node_arg, _s), _o in zip(args, arg_origins):
                if arg_name == pname:
                    arg_node = node_arg
            if arg_node is None and idx < len(positional):
                arg_node = positional[idx][0]
            literal_values = self._literal_values(arg_node, env) \
                if arg_node is not None else None
            sensitive_literal = bool(literal_values) and any(
                _literal_sensitive(v, broad=True)
                for v in literal_values)
            if sensitive_literal:
                arg_by_param["key:" + pname] = _tainted(line)
            elif literal_values:
                arg_by_param["key:" + pname] = Origins()
            elif idx < len(positional) and positional[idx][1]:
                arg_by_param["key:" + pname] = positional[idx][1]
            elif pname in named and named[pname]:
                arg_by_param["key:" + pname] = named[pname]
            else:
                arg_by_param["key:" + pname] = _tainted(line)
            if pname in named:
                arg_by_param[pname] = named[pname]
            elif param.get("variadic"):
                origins = Origins()
                for _node, o in positional[idx:]:
                    origins = origins.union(o)
                arg_by_param[pname] = origins
            elif idx < len(positional):
                arg_by_param[pname] = positional[idx][1]
            else:
                arg_by_param[pname] = Origins()
        for _hit_line, sink in summary.unconditional:
            ctx.hit(line, sink, _tainted(_hit_line))
        for pname, sink in summary.sink_params.items():
            origins = arg_by_param.get(pname, Origins())
            if origins:
                ctx.hit(line, sink, origins)
        for pname, sink in summary.sink_key_params.items():
            origins = arg_by_param.get("key:" + pname, Origins())
            if origins:
                ctx.hit(line, sink, origins)
        for prop, sink in summary.sink_props.items():
            prop_origins = self.prop_taint.get(prop) \
                or self._call_prop_origins.get(prop)
            if prop_origins and _is_proven(prop_origins):
                ctx.hit(line, sink, _tainted(line))
        for var_name, origins in summary.global_assign.items():
            mapped = self._map_origins(origins, arg_by_param, line)
            if mapped:
                env[var_name] = [mapped.copy(), line, None, None]
                if ctx.top_level:
                    prev = ctx.assigned.get(var_name)
                    ctx.assigned[var_name] = mapped if prev is None \
                        else prev.union(mapped)
        for prop, origins in summary.prop_assign.items():
            mapped = self._map_origins(origins, arg_by_param, line)
            if mapped and _is_proven(mapped):
                old = self.prop_taint.get(prop)
                self.prop_taint[prop] = _tainted(line) if old is None \
                    else old.union(_tainted(line))
        # By-ref params write back to caller variables.
        for idx, param in enumerate(summary.params):
            pname = param["name"]
            if not isinstance(pname, str) or not param.get("by_ref"):
                continue
            if pname not in summary.param_assign:
                continue
            if idx < len(positional) and positional[idx][0] is not None \
                    and positional[idx][0][0] in ("var", "ident"):
                mapped = self._map_origins(summary.param_assign[pname],
                                           arg_by_param, line)
                target_name = positional[idx][0][2]
                env[target_name] = [mapped.copy(), line, None, None]
                if ctx.top_level:
                    prev = ctx.assigned.get(target_name)
                    ctx.assigned[target_name] = mapped if prev is None \
                        else prev.union(mapped)
        if node is not None and summary.return_paths:
            mapped_paths = {}
            for rel, path_origins in summary.return_paths.items():
                mapped_paths[rel] = self._map_origins(
                    path_origins, arg_by_param, line)
            existing = ctx.call_paths.get(id(node)) or {}
            for rel, path_origins in mapped_paths.items():
                prev = existing.get(rel)
                existing[rel] = path_origins if prev is None \
                    else prev.union(path_origins)
            ctx.call_paths[id(node)] = existing
        return self._map_origins(summary.returns, arg_by_param, line)

    def _callback_summaries(self, node, env, ctx):
        """Summaries for a callback argument in any named form:
        closure, 'function_name', [$obj, 'method'],
        ['Class', 'method'], a variable holding any of those, or a
        first-class callable.  Cross-file names resolve through the
        summaries built for every file."""
        if node is None:
            return []
        if node[0] == "closure":
            return [self.closure_summary(ctx.path, node, env)]
        if node[0] == "str" and node[2]:
            name = node[2].strip()
            if "::" in name:
                # Static-method string callable, equally valid in
                # PHP as the array form: 'Class::method',
                # '\Ns\Class::method', 'self::method'.  Methods are
                # registered by method name, as for the array form.
                method = name.rsplit("::", 1)[-1].strip().lower()
                return list(self.methods.get(method, []))
            summary = self.functions.get(name.lower())
            if summary is None:
                summary = self.functions.get(
                    name.lower().rsplit("\\", 1)[-1])
            return [summary] if summary is not None else []
        if node[0] == "array" and len(node[2]) == 2:
            second = node[2][1][1]
            if second is not None and second[0] == "str" and second[2]:
                return list(self.methods.get(second[2].lower(), []))
            return []
        if node[0] in ("var", "ident"):
            entry = env.get(node[2])
            if entry is not None:
                if isinstance(entry[2], _Summary):
                    return [entry[2]]
                if isinstance(entry[2], tuple) and entry[2][0] == "func":
                    summary = self.functions.get(entry[2][1])
                    return [summary] if summary is not None else []
                if isinstance(entry[2], tuple) \
                        and entry[2][0] == "method":
                    return list(self.methods.get(entry[2][1], []))
                if entry[3] and isinstance(entry[3], str):
                    return self._callback_summaries(
                        ("str", node[1], entry[3], []), env, ctx)
            return []
        if node[0] == "call" and node[3] and node[3][0][0] == "...":
            func = node[2]
            if func[0] == "ident":
                summary = self.functions.get(
                    func[2].lower().rsplit("\\", 1)[-1])
                return [summary] if summary is not None else []
            if func[0] == "access" and func[4]:
                return list(self.methods.get(func[4].lower(), []))
        return []

    def _callback_return_hit(self, node, env, ctx, line, sink):
        """A registered callback's return value is exposed by the
        framework: add_filter content is rendered, a REST callback
        return is the public response, a shortcode return is screen
        HTML.  A proven secret in that return is a leak at the
        registration, for closure, named and cross-file callbacks.
        Returning only the filtered parameter or a retail value is
        clean; permission_callback returns are never passed here."""
        for summary in self._callback_summaries(node, env, ctx):
            origins = summary.returns
            for path_origins in summary.return_paths.values():
                origins = origins.union(path_origins)
            if _is_proven(origins):
                ctx.hit(line, sink, _tainted(line))

    def _rest_callback_nodes(self, node, env):
        """Callback nodes from register_rest_route args: a direct
        'callback' => ... entry, a list of route arrays, or a
        variable holding such an array (literal element tracked)."""
        nodes = []
        if node is None:
            return nodes
        if node[0] in ("array", "object"):
            for key_node, value_node in node[2]:
                key = key_node[2] if key_node is not None \
                    and key_node[0] in ("str", "ident") else None
                if key == "callback":
                    nodes.append(value_node)
                elif value_node is not None and value_node[0] in (
                        "array", "object"):
                    nodes.extend(self._rest_callback_nodes(
                        value_node, env))
            return nodes
        if node[0] in ("var", "ident", "access"):
            path = self._access_path(node, env)
            if path is not None:
                entry = env.get(self._path_key(
                    path[0], path[1] + ["callback"]))
                if entry is not None and entry[3] \
                        and isinstance(entry[3], str):
                    nodes.append(("str", node[1], entry[3], []))
        return nodes

    def _eval_call(self, node, env, ctx):
        _k, line, func, args = node
        # First-class callable creation: foo(...) / $obj->m(...)
        if args and args[0][0] == "...":
            return Origins()
        arg_origins = []
        for _name, arg, _spread in args:
            arg_origins.append(self.eval_expr(arg, env, ctx)
                               if arg is not None else Origins())
        all_arg_origins = Origins()
        for origins in arg_origins:
            all_arg_origins = all_arg_origins.union(origins)

        func_name, method_name, base_node = None, None, None
        if func[0] == "ident":
            func_name = func[2].lower().rsplit("\\", 1)[-1]
        elif func[0] == "access" and func[4]:
            method_name = func[4].lower()
            base_node = func[2]
        elif func[0] == "access" and func[3] is not None \
                and func[3][0] == "str" and func[3][2]:
            # Bracket-notation method call: el['append'](x) and
            # console['table'](x) are the same sinks as dot form.
            method_name = func[3][2].lower()
            base_node = func[2]
        elif func[0] in ("var", "ident"):
            func_name = None

        # Sink functions / methods: proven taint in any argument hits
        # wherever the call sits (operand, argument, condition...).
        sink = None
        if func_name and func_name in _SINK_CALLS:
            sink = _SINK_CALLS[func_name]
        if func_name and (func_name.startswith("wp_ajax_")
                          or func_name == "register_rest_route"):
            sink = "public-response"
        if method_name and method_name in _SINK_METHODS:
            sink = _SINK_METHODS[method_name]
        if method_name == "write" and base_node is not None \
                and base_node[0] == "ident" \
                and base_node[2].lower() == "document":
            sink = "log"
        if method_name in ("assign", "replace") and base_node is not None:
            # location.assign(url) / window.location.assign(url):
            # the secret leaves in the URL.  Object.assign and
            # $wpdb->replace keep their existing treatment.
            chain = []
            walk0 = base_node
            while walk0 is not None and walk0[0] == "access":
                if walk0[4]:
                    chain.append(walk0[4].lower())
                elif walk0[3] is not None and walk0[3][0] == "str" \
                        and walk0[3][2]:
                    chain.append(walk0[3][2].lower())
                walk0 = walk0[2]
            if walk0 is not None and walk0[0] in ("var", "ident"):
                chain.append(walk0[2].lower())
            if "location" in chain:
                sink = "log"
        if method_name == "write" and base_node is not None:
            chain = []
            walk0 = base_node
            while walk0 is not None and walk0[0] == "access":
                if walk0[4]:
                    chain.append(walk0[4].lower())
                elif walk0[3] is not None and walk0[3][0] == "str" \
                        and walk0[3][2]:
                    chain.append(walk0[3][2].lower())
                walk0 = walk0[2]
            if "clipboard" in chain:
                sink = "log"
        if func_name == "fetch":
            sink = "log"
        if func_name in _FIRST_ARG_SINKS and arg_origins:
            ctx.hit(line, _FIRST_ARG_SINKS[func_name], arg_origins[0])
        _ai_name = func_name or method_name or ""
        chain_names = [func_name or "", method_name or ""]
        walk = base_node
        while walk is not None and walk[0] == "access":
            if walk[4]:
                chain_names.append(walk[4].lower())
            elif walk[3] is not None and walk[3][0] == "str" \
                    and walk[3][2]:
                chain_names.append(walk[3][2].lower())
            walk = walk[2]
        if walk is not None and walk[0] in ("var", "ident"):
            chain_names.append(walk[2].lower().lstrip("$"))
        if method_name and "console" in chain_names:
            # Every console method writes to the log: table, dir,
            # group, assert, count, time and the rest, not only
            # log/info/warn/error/debug/trace.
            sink = "log"
        if any(w in chain_names for w in ("axios", "jquery", "$")) \
                and method_name in ("get", "post", "put", "patch",
                                    "delete", "request", "ajax"):
            sink = "log"
        if re.search(r"(^|_)(ai|llm)(_|$)|embedding|embed_text"
                     r"|tool_(call|result|definition|schema)"
                     r"|ask_\w*ai|send_to_\w+", _ai_name):
            sink = "language-model-tool"
        if any(any(word in name for word in
                   ("openai", "anthropic", "gemini", "completions",
                    "llm", "chat_completion"))
               for name in chain_names):
            sink = "language-model-tool"
        if func_name == "json_encode" and args and args[0][1] is not None \
                and args[0][1][0] in ("var", "ident", "access", "array",
                                      "object", "call"):
            sink = "public-response"
        if sink and func_name in ("var_export", "print_r") \
                and len(args) >= 2 and args[1][1] is not None \
                and args[1][1][0] == "ident" \
                and args[1][1][2].lower() == "true":
            sink = None  # returning form; taint flows to the result
        if sink == "screen" and method_name in _DOM_INSERT_METHODS \
                and base_node is not None \
                and base_node[0] not in ("var", "ident"):
            all_arg_origins = all_arg_origins.union(
                self.eval_expr(base_node, env, ctx))
        if sink:
            ctx.hit(line, sink, all_arg_origins)
        # Registered callback returns are framework-exposed sinks.
        if func_name == "add_filter" and len(args) >= 2:
            self._callback_return_hit(args[1][1], env, ctx, line,
                                      "screen")
        elif func_name == "add_shortcode" and len(args) >= 2:
            self._callback_return_hit(args[1][1], env, ctx, line,
                                      "screen")
        elif func_name == "register_rest_route" and len(args) >= 3:
            for callback_node in self._rest_callback_nodes(
                    args[2][1], env):
                self._callback_return_hit(callback_node, env, ctx,
                                          line, "public-response")
        if method_name in ("send", "sendmail") and base_node is not None \
                and base_node[0] in ("var", "ident"):
            prefix = base_node[2] + "\0"
            for key, entry in env.items():
                if key.startswith(prefix) and _is_proven(entry[0]):
                    ctx.hit(line, "log", entry[0])
            for prop in ("Body", "AltBody", "Subject"):
                proven = self.prop_taint.get("mail:" + prop)
                if proven and _is_proven(proven):
                    ctx.hit(line, "log", proven)

        if func_name in ("array_push", "array_unshift") and args:
            target_node = args[0][1]
            pushed = Origins()
            for origins in arg_origins[1:]:
                pushed = pushed.union(origins)
            if target_node is not None and target_node[0] in (
                    "var", "ident", "access"):
                path = self._access_path(target_node, env)
                if path is not None:
                    root, segments = path
                    self._set_path(env, ctx, root,
                                   segments + ["\0push"], pushed, line)
                    # Exact numeric slots when the starting index is
                    # known, so a safe pushed element stays safe:
                    # $o=[]; array_push($o,$retail,$supplier_cost);
                    # echo $o[0] passes, echo $o[1] fails.  When the
                    # existing length is unknown the union stays on
                    # the container as an element-secret, so any
                    # numeric/dynamic read still fails.
                    base_key = self._path_key(root, segments)
                    prefix = base_key + "\0"
                    numeric = []
                    for key in list(env):
                        if key.startswith(prefix):
                            seg = key[len(prefix):].split("\0")[0]
                            if seg.isdigit():
                                numeric.append(int(seg))
                    root_entry = env.get(base_key)
                    known = root_entry is not None and (
                        numeric or not root_entry[0]
                        or base_key + "\0arraylit" in env)
                    values = list(zip(
                        [arg for _n, arg, _s in args[1:]],
                        arg_origins[1:]))
                    if known and func_name == "array_unshift":
                        shift = len(values)
                        moved = {}
                        for key in list(env):
                            if key.startswith(prefix):
                                rest = key[len(prefix):]
                                seg, _sep, tail = rest.partition("\0")
                                if seg.isdigit():
                                    moved[prefix + str(int(seg) + shift)
                                          + (_sep + tail if _sep
                                             else "")] = env.pop(key)
                        env.update(moved)
                        numeric = [n + shift for n in numeric]
                        start = 0
                    elif known:
                        start = max(numeric) + 1 if numeric else 0
                    else:
                        start = None
                    if start is not None:
                        for offset, (arg_node, origins) in enumerate(
                                values):
                            slot = segments + [str(start + offset)]
                            self._set_path(env, ctx, root, slot,
                                           origins, line)
                            self._set_structure(env, ctx, root, slot,
                                                arg_node, line)
                    elif pushed:
                        old = env.get(base_key)
                        merged = _containerize(
                            pushed, element=True).union(
                                old[0]) if old else _containerize(
                                    pushed, element=True)
                        env[base_key] = [merged.copy(), line, None,
                                         old[3] if old else None]
                        self._record_assigned(ctx, base_key, merged)
            return Origins()
        if func_name in ("array_merge", "array_merge_recursive") \
                and args:
            # Exact element slots, like array_push: merging retail
            # then supplier cost, index 0 is safe and index 1 leaks.
            paths, merged, next_index, unknown = {}, Origins(), 0, False
            for (_name, arg, _spread), origins in zip(args,
                                                      arg_origins):
                merged = merged.union(origins)
                items = None
                if arg is not None and arg[0] in ("array", "object"):
                    items = [(key, value_origins)
                             for key, value_origins, _node in
                             ctx.array_item_origins.get(id(arg), [])]
                elif arg is not None and arg[0] in (
                        "var", "ident", "access"):
                    src = self._access_path(arg, env)
                    if src is not None:
                        prefix = self._path_key(*src) + "\0"
                        found = {}
                        for key, entry in env.items():
                            if key.startswith(prefix):
                                seg = key[len(prefix):].split("\0")[0]
                                if seg and seg not in (
                                        "keys", "values", "elemonly",
                                        "arraylit", "push"):
                                    found[seg] = entry[0]
                        if found:
                            items = [(None if seg.isdigit() else seg,
                                      found[seg])
                                     for seg in sorted(
                                         found,
                                         key=lambda s: (not s.isdigit(),
                                                        int(s) if s.isdigit()
                                                        else s))]
                if items is None:
                    if origins:
                        unknown = True
                    continue
                for key, value_origins in items:
                    segment = str(next_index) if key is None else key
                    if key is None:
                        next_index += 1
                    paths[(segment,)] = value_origins
            if paths and not unknown:
                ctx.call_paths[id(node)] = paths
            return _containerize(merged, element=True)
        if func_name == "define" and len(args) >= 2:
            name_node = args[0][1]
            if name_node is not None and name_node[0] == "str" \
                    and name_node[2]:
                if arg_origins[1]:
                    self.const_taint[name_node[2]] = arg_origins[1].copy()
                elif name_node[2] in self.const_taint and \
                        not _is_proven(arg_origins[1]):
                    pass  # keep earlier proven definition
            return Origins()
        # JS iteration / promise chains: closure receives element.
        if method_name in ("map", "foreach", "filter", "find", "some",
                           "every", "then", "catch", "finally",
                           "reduce") and args and args[0][1] is not None \
                and args[0][1][0] == "closure":
            if base_node is not None and base_node[0] in ("array",
                                                          "object"):
                self.eval_expr(base_node, env, ctx)
                items = ctx.array_item_origins.get(id(base_node)) or []
                elem = Origins()
                for _k2, value_origins, _v in items:
                    elem = elem.union(_scalarize(value_origins))
            elif base_node is not None:
                elem = _scalarize(self.eval_expr(base_node, env, ctx))
            else:
                elem = Origins()
            summary = self.closure_summary(ctx.path, args[0][1], env)
            result = self._apply_summary(
                summary, [(None, None, False)], [elem], env, ctx, line)
            return result.union(elem)
        # Proven-safe wrappers: result is clean, arguments visited.
        if func_name and (func_name in _SAFE_CALLS
                          or func_name.startswith(("redact", "mask"))):
            return Origins()
        if func_name in ("isset", "empty", "unset"):
            return Origins()
        if func_name in ("exit", "die"):
            ctx.hit(line, "log", all_arg_origins)
            return Origins()
        if sink and func_name not in (
                "esc_html", "esc_attr", "esc_textarea", "json_encode",
                "print_r", "var_export"):
            # A sink call's return value (response, boolean, count)
            # does not carry the secret that was sent to the sink.
            return Origins()
        if method_name in _SINK_METHODS:
            return Origins()

        # Keyed meta / option getters.
        if func_name in _META_GETTERS or func_name in _OPTION_GETTERS:
            key_index = 1 if func_name in _META_GETTERS else 0
            if len(args) <= key_index:
                return _tainted(line, container=True)  # whole payload
            key_node = args[key_index][1]
            values = self._literal_values(key_node, env)
            if values is not None and values:
                if any(_literal_sensitive(v, broad=True)
                       for v in values):
                    return _tainted(line)
                return Origins()
            key_origins = self.eval_expr(key_node, env, ctx) \
                if key_node is not None else Origins()
            param_origins = Origins(
                {"keyparam:" + o[6:] for o in key_origins
                 if o.startswith("param:")}, line)
            if param_origins:
                return param_origins
            return _tainted(line)  # dynamic key can select the secret

        if func_name in ("getallheaders", "apache_request_headers"):
            # Whole request-header payload: Authorization and any
            # API-key header are credentials.  A named safe header
            # read stays clean through the safe-field path, while
            # ['Authorization'] is a sensitive field name.
            return _tainted(line, container=True)
        if func_name in ("constant", "getenv"):
            if args and args[0][1] is not None \
                    and args[0][1][0] == "str" and args[0][1][2]:
                name = args[0][1][2]
                defined = self.const_taint.get(name)
                if defined:
                    # A constant defined from a secret, read back
                    # through constant(), same-file and cross-file
                    # (seed evaluates the define before scan).
                    return defined.copy()
                if _literal_sensitive(name, broad=True):
                    return _tainted(line)
                return Origins()
            return all_arg_origins
        # extract / parse_str taint the local scope.
        if func_name in ("extract", "parse_str", "mb_parse_str"):
            if all_arg_origins:
                env["\0extract"] = [all_arg_origins.copy(), line, None,
                                    None]
            return Origins()
        if func_name == "get_defined_vars":
            for entry in env.values():
                if entry[0]:
                    return _tainted(line)
            return Origins()
        if func_name == "compact":
            origins = Origins()
            for _name, arg, _s in args:
                if arg is not None and arg[0] == "str" \
                        and _literal_sensitive(arg[2], broad=True):
                    origins = origins.union(_tainted(line))
            return origins.union(all_arg_origins)

        # Dynamic dispatch through a known callable.
        if func_name in ("call_user_func", "call_user_func_array") \
                and args:
            callable_node = args[0][1]
            rest_args = args[1:]
            rest_origins = arg_origins[1:]
            if func_name == "call_user_func_array" and rest_args:
                # Second argument is the argument array.
                rest_origins = [arg_origins[1]] if len(arg_origins) > 1 \
                    else []
                rest_args = [(None, rest_args[0][1], False)]
            return self._call_callable(callable_node, rest_args,
                                       rest_origins, env, ctx, line)
        if func_name in ("array_map", "array_filter", "array_walk") \
                and args:
            callable_node = args[0][1]
            rest_origins = Origins()
            for origins in arg_origins[1:]:
                rest_origins = rest_origins.union(origins)
            result = self._call_callable(
                callable_node, [(None, None, False)], [rest_origins],
                env, ctx, line)
            return result.union(rest_origins)

        # Known user function summary.
        if func_name and func_name in self.functions:
            return self._apply_summary(self.functions[func_name], args,
                                       arg_origins, env, ctx, line,
                                       node=node)
        # Direct SQL reads: $wpdb->get_var('SELECT supplier_cost ..')
        # is a sensitive source even though no sensitive variable
        # name appears.  Retail/balance columns stay clean here;
        # balance mutation is high-risk classification, above.
        if method_name in ("get_var", "get_row", "get_results",
                           "get_col", "get_results_by_id") and args:
            sql_literals = []

            def collect_sql(node):
                if isinstance(node, tuple):
                    if node and node[0] == "str" and len(node) > 2 \
                            and isinstance(node[2], str):
                        sql_literals.append(node[2])
                        return
                    for part in node:
                        if isinstance(part, (tuple, list)):
                            collect_sql(part)
                elif isinstance(node, list):
                    for part in node:
                        collect_sql(part)

            collect_sql(args[0][1])
            sql = " ".join(sql_literals)
            if sql and re.search(
                    r"\bselect\b", sql, re.I) and any(
                        _is_sensitive_name(word)
                        for word in re.findall(
                            r"[A-Za-z_][A-Za-z0-9_]*", sql)):
                if method_name in ("get_row", "get_results"):
                    return _tainted(line, container=True)
                return _tainted(line)
        # Known method summary (any class; conservative by name).
        if method_name in ("send", "sendmail") and base_node is not None \
                and base_node[0] in ("var", "ident"):
            prefix = base_node[2] + "\0"
            for key, entry in env.items():
                if key.startswith(prefix) and _is_proven(entry[0]):
                    ctx.hit(line, "log", entry[0])
            for prop in ("Body", "AltBody", "Subject"):
                proven = self.prop_taint.get("mail:" + prop)
                if proven and _is_proven(proven):
                    ctx.hit(line, "log", proven)
        if method_name and method_name in self.methods:
            if base_node is not None and base_node[0] in (
                    "new", "call", "access"):
                self.eval_expr(base_node, env, ctx)
            saved_props = self._call_prop_origins
            if base_node is not None and base_node[0] in ("var", "ident"):
                prefix = base_node[2] + "\0"
                self._call_prop_origins = {
                    key[len(prefix):]: entry[0]
                    for key, entry in env.items()
                    if key.startswith(prefix)}
            origins = Origins()
            for summary in self.methods[method_name]:
                origins = origins.union(self._apply_summary(
                    summary, args, arg_origins, env, ctx, line,
                    node=node))
            self._call_prop_origins = saved_props
            if method_name in _SAFE_METHODS:
                return Origins()
            return origins.union(all_arg_origins) \
                if _is_sensitive_name(method_name) else origins

        # Variable function / closure variable / callable meta.
        if func[0] in ("var", "ident"):
            entry = env.get(func[2])
            if entry and entry[2] is not None:
                meta = entry[2]
                if isinstance(meta, _Summary):
                    return self._apply_summary(meta, args, arg_origins,
                                               env, ctx, line, node=node)
                if isinstance(meta, tuple) and meta[0] == "func":
                    return self._call_named(meta[1], args, arg_origins,
                                            env, ctx, line)
                if isinstance(meta, tuple) and meta[0] == "method":
                    return self._call_method_named(
                        meta[1], args, arg_origins, env, ctx, line)
            if entry and entry[3]:
                # $fn = 'error_log'; $fn($supplier_cost);
                return self._call_named(entry[3].lower(), args,
                                        arg_origins, env, ctx, line)
            func_origins = self._var_origins(func[2], env, ctx, line)
            return func_origins.union(all_arg_origins)
        if func[0] == "closure":
            summary = self.closure_summary(ctx.path, func, env)
            return self._apply_summary(summary, args, arg_origins, env,
                                       ctx, line, node=node)
        if func[0] == "access":
            # Method / static call without a known summary.
            if method_name in _SAFE_METHODS:
                return Origins()
            if method_name == "get_meta" or method_name == "get_option":
                values = self._literal_values(args[0][1], env) \
                    if args else None
                if values is not None and values:
                    return _tainted(line) if any(
                        _literal_sensitive(v, broad=True)
                        for v in values) else Origins()
                return _tainted(line)
            origins = all_arg_origins
            if method_name and _is_sensitive_name(method_name):
                origins = origins.union(_tainted(line))
            if base_node is not None and base_node[0] in ("var", "ident"):
                entry = env.get(base_node[2])
                if entry and entry[0]:
                    origins = origins.union(entry[0])
                elif _is_whole_name(base_node[2]) \
                        or _is_sensitive_name(base_node[2]):
                    # Whole payload object: unknown method can expose
                    # the secret field; safe accessors handled above.
                    origins = origins.union(_tainted(line))
            elif base_node is not None and base_node[0] not in (
                    "ident",):
                origins = origins.union(
                    self.eval_expr(base_node, env, ctx))
            return origins
        if func[0] not in ("ident",):
            func_origins = self.eval_expr(func, env, ctx)
            return func_origins.union(all_arg_origins)
        # Unknown plain function: taint flows from arguments, and a
        # sensitive-named getter returns a secret.
        origins = all_arg_origins
        if func_name and _is_sensitive_name(func_name):
            origins = origins.union(_tainted(line))
        if func_name and re.search(
                r"(?:supplier|provider|plan|order|customer|user)"
                r"_(?:data|details|response|payload|profile|rows|result"
                r"|info|fetch|get|request)$"
                r"|^(?:fetch|get|request)_(?:supplier|provider)", func_name):
            origins = origins.union(_tainted(line, container=True))
        return origins

    def _call_named(self, name, args, arg_origins, env, ctx, line):
        all_origins = Origins()
        for origins in arg_origins:
            all_origins = all_origins.union(origins)
        if name in _SINK_CALLS:
            ctx.hit(line, _SINK_CALLS[name], all_origins)
            return Origins()
        if name in _SAFE_CALLS or name.startswith(("redact", "mask")):
            return Origins()
        if "::" in name:
            method = name.rsplit("::", 1)[-1].strip()
            return self._call_method_named(method, args, arg_origins,
                                           env, ctx, line)
        if name in self.functions:
            return self._apply_summary(self.functions[name], args,
                                       arg_origins, env, ctx, line)
        short = name.rsplit("\\", 1)[-1]
        if short in self.functions:
            return self._apply_summary(self.functions[short], args,
                                       arg_origins, env, ctx, line)
        return all_origins

    def _call_method_named(self, name, args, arg_origins, env, ctx, line):
        all_origins = Origins()
        for origins in arg_origins:
            all_origins = all_origins.union(origins)
        if name in _SINK_METHODS:
            ctx.hit(line, _SINK_METHODS[name], all_origins)
            return Origins()
        if name in self.methods:
            origins = Origins()
            for summary in self.methods[name]:
                origins = origins.union(self._apply_summary(
                    summary, args, arg_origins, env, ctx, line))
            return origins
        return all_origins

    def _call_callable(self, callable_node, args, arg_origins, env, ctx,
                       line):
        if callable_node is None:
            return Origins()
        if callable_node[0] == "str" and callable_node[2]:
            return self._call_named(callable_node[2].strip().lower(),
                                    args, arg_origins, env, ctx, line)
        if callable_node[0] == "array" and len(callable_node[2]) == 2:
            second = callable_node[2][1][1]
            if second[0] == "str" and second[2]:
                return self._call_method_named(
                    second[2].lower(), args, arg_origins, env, ctx, line)
        if callable_node[0] == "closure":
            summary = self.closure_summary(ctx.path, callable_node, env)
            return self._apply_summary(summary, args, arg_origins, env,
                                       ctx, line)
        if callable_node[0] in ("var", "ident"):
            entry = env.get(callable_node[2])
            if entry and isinstance(entry[2], _Summary):
                return self._apply_summary(entry[2], args, arg_origins,
                                           env, ctx, line)
            if entry and entry[3] and isinstance(entry[3], str):
                return self._call_named(entry[3].strip().lower(), args,
                                        arg_origins, env, ctx, line)
        all_origins = Origins()
        for origins in arg_origins:
            all_origins = all_origins.union(origins)
        return all_origins


# --- Source extraction / legacy text scan ------------------------------
def _extract_scripts(text):
    scripts = []
    for m in re.finditer(r"<script\b[^>]*>(.*?)</script\s*>", text,
                         re.I | re.S):
        body = m.group(1)
        # Preserve line numbers.
        prefix = "\n" * text[:m.start(1)].count("\n")
        scripts.append(prefix + body)
    return scripts


def _find_php_close(text, start):
    """Index of the ?> closing a PHP block, ignoring ?> inside
    quoted strings, heredocs and block comments."""
    i, n = start, len(text)
    while i < n:
        if text.startswith("?>", i):
            return i
        c = text[i]
        if c in ("'", '"', "`"):
            i += 1
            while i < n and text[i] != c:
                if text[i] == "\\":
                    i += 1
                i += 1
            i += 1
            continue
        if text.startswith("/*", i):
            j = text.find("*/", i + 2)
            i = n if j < 0 else j + 2
            continue
        if text.startswith("<<<", i):
            m = re.match(r"<<<[ \t]*(?:'([A-Za-z_]\w*)'|\"([A-Za-z_]\w*)\""
                         r"|([A-Za-z_]\w*))", text[i:])
            if m:
                marker = m.group(1) or m.group(2) or m.group(3)
                endm = re.search(r"(?m)^[ \t]*" + re.escape(marker)
                                 + r"\b", text[i:])
                i = i + (endm.end() if endm else n - i)
                continue
        i += 1
    return n


def _extract_php(text):
    """Blank everything outside <?php ... ?> / <?= ... ?>, preserving
    line numbers, and collect inline <script> bodies separately."""
    scripts = _extract_scripts(text)
    out, pos = [], 0

    def blank(segment):
        return "".join("\n" if ch == "\n" else " " for ch in segment)

    while pos < len(text):
        start = text.find("<?", pos)
        if start < 0:
            out.append(blank(text[pos:]))
            break
        out.append(blank(text[pos:start]))
        if text.startswith("<?xml", start):
            out.append(blank("<?xml"))
            pos = start + 5
            continue
        short_echo = text.startswith("<?=", start)
        if short_echo:
            tag_len = 3
        elif text.startswith("<?php", start):
            tag_len = 5
        elif re.match(r"<\?\s", text[start:start + 3]):
            tag_len = 2
        else:
            out.append("  ")
            pos = start + 2
            continue
        end = _find_php_close(text, start + tag_len)
        out.append("echo " if short_echo else " " * tag_len)
        out.append(text[start + tag_len:end])
        out.append("; " if short_echo else "  ")
        pos = end + 2 if end < len(text) else len(text)
    return "".join(out), scripts

def _legacy_scan(path, text, added_lines=None, seed_names=()):
    """Non-PHP/JS text (Python, YAML, shell, CSS, JSON): a sink and a
    sensitive identifier on the same logical line fail.  String
    literals are masked first so pattern tables naming the fields do
    not false-fail; a sensitive literal used as a key still counts."""
    hits = []
    seed_bare = {_bare(n) for n in seed_names}
    lines = text.splitlines()
    buf, start = [], 1
    logical = []
    for i, raw in enumerate(lines, 1):
        if not buf:
            start = i
        buf.append(raw)
        if not raw.rstrip().endswith(("\\", ",", "(", "[", "{")):
            logical.append((start, i, "\n".join(buf)))
            buf = []
    if buf:
        logical.append((start, len(lines), "\n".join(buf)))
    for start, end, stmt in logical:
        sink = _sink_for(path, stmt)
        if not sink:
            continue
        masked = re.sub(r"'(?:[^'\\]|\\.)*'|\"(?:[^\"\\]|\\.)*\"",
                        lambda m: m.group(0) if _literal_sensitive(
                            m.group(0)[1:-1]) else "''", stmt)
        sensitive = SENSITIVE_IDENT.search(masked) or re.search(
            r"\b(?:" + _SENSITIVE_NAME + r")\w*\b", masked, re.I)
        seeded = any(re.search(r"\$?" + re.escape(n) + r"\b", masked)
                     for n in seed_bare if n)
        if sensitive or seeded:
            if added_lines is None or any(
                    n in added_lines for n in range(start, end + 1)):
                hits.append({"path": path, "line": start, "sink": sink,
                             "source_line": start})
    return hits


def scan_text(path, text, added_lines=None, initial_taint=None):
    """Return leak hits [{path,line,sink,source_line}] for one file."""
    analyzer = _Analyzer({path: text},
                         {path: added_lines} if added_lines is not None
                         else {})
    analyzer.build_summaries()
    analyzer.build_seed(initial_taint)
    return analyzer.scan()


def _cross_file_seed(files):
    analyzer = _Analyzer(files)
    analyzer.build_summaries()
    analyzer.build_seed()
    return {name: (origins.line or 1, "tainted")
            for name, origins in analyzer.seed.items()}


def check(paths, files, labels=(), added=None):
    """files: {path: text}. added: {path: set(line numbers)} or None.

    Returns (ok, tier, reasons, hits). High tier without the
    policy-approved label fails: that label is only applied after
    independent reviewer and security PASS on the exact head.
    """
    diff_text = "\n".join(files.values())
    tier, reasons = classify(paths, diff_text)
    scan_files = {p: t for p, t in files.items()
                  if not p.startswith(("tests/", "stories/"))}
    analyzer = _Analyzer(scan_files, added or {})
    hits = analyzer.run()
    ok = not hits
    if tier == "high" and "policy-approved" not in labels:
        ok = False
        reasons.append("high-risk-without-policy-approved:"
                       "independent review and security PASS on exact "
                       "head required before auto-merge")
    return ok, tier, reasons, hits


def _git(*args):
    return subprocess.run(["git", *args], capture_output=True, text=True,
                          check=True).stdout


_BINARY_SUFFIXES = (".png", ".jpg", ".jpeg", ".webp", ".gif", ".ico",
                    ".woff", ".woff2", ".zip", ".gz", ".pdf")


def _deployable_names():
    # All deployable wp-content, not only plugins/themes:
    # mu-plugins are auto-loaded by WordPress, and any other
    # wp-content root can be deployed or included.  A source in
    # plugins with an unchanged sink in mu-plugins (or the reverse)
    # is a changed-dependent leak, not an invisible one.
    root = Path("wp-content")
    if not root.exists():
        return []
    return sorted(str(p) for p in root.rglob("*") if p.is_file()
                  and "tests" not in p.parts)


def _read_files(names):
    files = {}
    for name in names:
        p = Path(name)
        if not p.exists():
            continue  # deleted in this change
        if not p.is_file():
            raise OSError(f"unscannable {name}")
        if p.suffix.lower() in _BINARY_SUFFIXES:
            continue
        files[name] = p.read_text(errors="strict")
    return files


def _base_files(base, extra_names):
    """Deployable tree plus changed paths as they were at base."""
    import io
    import tarfile
    files = {}
    for root in ("wp-content",):
        try:
            archive = subprocess.run(
                ["git", "archive", base, "--", root],
                capture_output=True, check=True).stdout
            with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
                for member in tar.getmembers():
                    if not member.isfile() or "tests" in Path(
                            member.name).parts or Path(
                            member.name).suffix.lower() in \
                            _BINARY_SUFFIXES:
                        continue
                    handle = tar.extractfile(member)
                    if handle is not None:
                        files[member.name] = handle.read().decode(
                            "utf-8", errors="strict")
        except (subprocess.CalledProcessError, tarfile.TarError,
                UnicodeDecodeError):
            continue  # root did not exist at base
    for name in extra_names:
        if name in files or Path(name).suffix.lower() in \
                _BINARY_SUFFIXES:
            continue
        try:
            files[name] = _git("show", f"{base}:{name}")
        except subprocess.CalledProcessError:
            continue  # did not exist at base (new file)
    return files


def _scan(files, added):
    scan_files = {p: t for p, t in files.items()
                  if not p.startswith(("tests/", "stories/"))}
    analyzer = _Analyzer(scan_files, added)
    return analyzer, analyzer.run()


_TRUTHY = r"(?:true|1|yes|on|enabled)"
_FALSY = r"(?:false|0|no|off|disabled)"
_GUARD_KEYWORDS = {
    "if", "elseif", "else", "while", "return", "exit", "die",
    "throw", "continue", "break", "true", "false", "null", "new",
    "function", "define",
}


def _guard_line_kind(line):
    """Kind of guard a single line is, or None.  Deleting such a
    line above a pre-existing leak switches that leak on, even
    though no added line names it and hit counts do not change."""
    s = line.strip()
    if not s or s.startswith(("//", "#", "*", "/*")):
        return None
    if "permission_callback" in s \
            and "__return_true" not in s:
        return "permission"
    if re.search(r"\b(?:check_admin_referer|check_ajax_referer)\s*\(",
                 s):
        return "permission"
    if "__return_false" in s or re.search(
            r"\b(?:remove_action|remove_filter)\s*\(", s):
        return "disable-hook"
    if re.match(r"(?:if|elseif|while)\s*\(.*\)\s*\{?\s*"
                r"(?:return\b|exit\b|die\b|wp_die\s*\(|throw\b"
                r"|continue\b|break\b)", s):
        return "conditional-exit"
    if re.match(r"(?:if|elseif|while)\s*\(.+\)\s*\{?\s*:?\s*$", s):
        return "condition"
    if re.match(r"\}?\s*else\s*(?:if\s*\(.+\))?\s*\{?\s*:?\s*$", s):
        return "condition"
    if re.match(r"(?:return(?:\s+[^;]*)?|exit(?:\s*\(.*\))?"
                r"|die(?:\s*\(.*\))?|wp_die\s*\(.*\)"
                r"|throw\b.*|continue|break)\s*;?\s*$", s):
        return "early-exit"
    if re.search(r"(?:\$[A-Za-z_]\w*(?:\s*\[[^\]]*\]"
                 r"|\s*->\s*[A-Za-z_]\w*)?\s*=(?![=>])"
                 r"|define\s*\([^,]+,|['\"][A-Za-z_]\w*['\"]\s*=>)"
                 r"\s*['\"]?" + _FALSY + r"['\"]?\s*[;,)]", s, re.I):
        return "false-assignment"
    return None


def _guard_equivalent(deleted_line, added_line):
    """An added guard replaces a deleted one when it is the same
    kind of guard over a shared condition/name, so a refactor that
    keeps the guard passes while a bare deletion fails."""
    kind = _guard_line_kind(deleted_line)
    if kind is None or _guard_line_kind(added_line) is None:
        return False
    if " ".join(deleted_line.split()) == \
            " ".join(added_line.split()):
        return True
    if kind == "permission" and "permission_callback" in added_line:
        return True
    deleted_names = {w.lower() for w in
                     re.findall(r"[A-Za-z_]\w*", deleted_line)} \
        - _GUARD_KEYWORDS
    added_names = {w.lower() for w in
                   re.findall(r"[A-Za-z_]\w*", added_line)} \
        - _GUARD_KEYWORDS
    if deleted_names & added_names:
        return True
    # A bare early exit replaced by another bare early exit.
    return kind == "early-exit" and not deleted_names \
        and _guard_line_kind(added_line) == "early-exit"


def _enabling_hits(analyzer, files, added, head_hits=(), deleted=None):
    """Enabling a pre-existing leak touches that leak, even when the
    added line does not name the leak function:

    - adding the call/hook: leak(); add_action('init', 'leak');
    - flipping a guard: $enabled = false -> true (also define(),
      $config['enabled'] = true, return true in a guard function,
      or an added if (true) condition) where the guard name is used
      in a condition in a file holding a hit or calling a leak;
    - adding include/require of a file whose top level leaks
      (transitively through literal includes);
    - deleting a guard: removing a conditional early exit, an
      early return, a wrapping condition, a permission_callback, a
      disabling hook or a false assignment above a pre-existing
      leak, with no equivalent guard added back in that file.

    A safe flip/include/deletion, or one whose name guards no hit,
    passes.  Fully dynamic include targets with no literal name are
    the documented neutral-name residual."""
    added_text = {}
    for path, lines in added.items():
        # Only deployable code can enable a leak.  Fixture strings
        # in tests/stories and examples in this gate's own comments
        # are not enabling changes.
        if not path.startswith("wp-content/"):
            continue
        text = files.get(path, "").splitlines()
        added_text[path] = [text[n - 1] for n in sorted(lines)
                            if 1 <= n <= len(text)]
    called = set()
    for lines in added_text.values():
        for line in lines:
            # Call/hook forms only: leak(); $o->leak();
            # add_action('init', 'leak'); $cb = 'leak';
            # Including a file named leak.php is not calling leak().
            called.update(w.lower() for w in re.findall(
                r"([A-Za-z_]\w*)\s*\(", line))
            called.update(w.lower() for w in re.findall(
                r"['\"]([A-Za-z_][A-Za-z0-9_\\]*)['\"]", line))
    hits, seen = [], set()

    def report(path, line, sink):
        key = (path, line, sink)
        if key not in seen:
            seen.add(key)
            hits.append({"path": path, "line": line, "sink": sink,
                         "source_line": line, "source_path": path})

    summaries = list(analyzer.functions.items())
    for name, methods in analyzer.methods.items():
        summaries.extend((name, m) for m in methods)
    leak_summaries = [(name.rsplit("\\", 1)[-1], summary)
                      for name, summary in summaries
                      if summary.unconditional]
    for name, summary in leak_summaries:
        if name in called:
            for hit_line, sink in summary.unconditional:
                report(summary.path or "?", hit_line, sink)

    # --- guard flips -------------------------------------------------
    guard_names = set()
    literal_true_condition_files = set()
    for path, lines in added_text.items():
        for line in lines:
            for m in re.finditer(
                    r"\$?([A-Za-z_]\w*)\s*(?:\]|->\s*([A-Za-z_]\w*))?"
                    r"\s*=(?![=>])\s*['\"]?" + _TRUTHY + r"['\"]?\s*;",
                    line, re.I):
                guard_names.add((m.group(2) or m.group(1)).lower())
            for m in re.finditer(
                    r"define\s*\(\s*['\"]([A-Za-z_]\w*)['\"]\s*,\s*"
                    r"['\"]?" + _TRUTHY + r"\b", line, re.I):
                guard_names.add(m.group(1).lower())
            for m in re.finditer(
                    r"['\"]([A-Za-z_]\w*)['\"]\s*(?:=>|:)\s*['\"]?"
                    + _TRUTHY + r"\b", line, re.I):
                guard_names.add(m.group(1).lower())
            for m in re.finditer(
                    r"(?:\[\s*['\"]([A-Za-z_]\w*)['\"]\s*\]"
                    r"|->\s*([A-Za-z_]\w*))\s*=(?![=>])\s*['\"]?"
                    + _TRUTHY + r"\b", line, re.I):
                guard_names.add((m.group(1) or m.group(2)).lower())
            for m in re.finditer(
                    r"(?:update_option|add_option|set_transient)"
                    r"\s*\(\s*['\"]([A-Za-z_]\w*)['\"]\s*,\s*['\"]?"
                    + _TRUTHY + r"\b", line, re.I):
                guard_names.add(m.group(1).lower())
            if re.search(r"\breturn\s+true\s*;", line):
                before = files.get(path, "").splitlines()
                added_line_no = None
                for n in sorted(added.get(path, ())):
                    if 1 <= n <= len(before) and before[n - 1] == line:
                        added_line_no = n
                if added_line_no:
                    for prev in range(added_line_no, 0, -1):
                        fm = re.search(
                            r"function\s+([A-Za-z_]\w*)\s*\(",
                            before[prev - 1])
                        if fm:
                            guard_names.add(fm.group(1).lower())
                            break
            if re.search(r"\b(?:if|elseif|while)\s*\(\s*"
                         r"(?:true|1)\s*\)", line):
                literal_true_condition_files.add(path)
    if guard_names or literal_true_condition_files:
        def guards_hit(path):
            if path in literal_true_condition_files:
                return True
            for raw in files.get(path, "").splitlines():
                if not re.search(r"\b(?:if|elseif|while)\b|\?|&&|\|\|",
                                 raw):
                    continue
                words = {w.lower() for w in
                         re.findall(r"[A-Za-z_]\w*", raw)}
                if words & guard_names:
                    return True
            return False

        for hit in head_hits:
            if guards_hit(hit["path"]):
                report(hit["path"], hit["line"], hit["sink"])
        for name, summary in leak_summaries:
            for path, text in files.items():
                if path == summary.path:
                    continue
                if re.search(r"\b" + re.escape(name) + r"\b", text) \
                        and guards_hit(path):
                    for hit_line, sink in summary.unconditional:
                        report(summary.path or "?", hit_line, sink)
                    break

    # --- include / require -------------------------------------------
    def include_targets(text):
        targets = []
        for m in re.finditer(
                r"\b(?:include|include_once|require|require_once)\b"
                r"[^;]*?['\"]([^'\"]+)['\"]", text):
            targets.append(m.group(1))
        return targets

    def resolve(target):
        base = target.replace("\\", "/").rstrip("/").split("/")[-1]
        return [p for p in files
                if p == target or p.endswith("/" + target.lstrip("/"))
                or p.rsplit("/", 1)[-1] == base]

    included = []
    for path, lines in added_text.items():
        joined = "\n".join(lines)
        if not re.search(
                r"\b(?:include|include_once|require|require_once)\b",
                joined):
            continue
        targets = include_targets(joined)
        if not targets:
            targets = re.findall(r"['\"]([^'\"]+\.(?:php|inc|js))['\"]",
                                 joined)
        for target in targets:
            included.extend(resolve(target))
    queue, visited = list(included), set()
    while queue:
        path = queue.pop()
        if path in visited:
            continue
        visited.add(path)
        for target in include_targets(files.get(path, "")):
            queue.extend(resolve(target))
    if visited:
        definition_lines = {
            (summary.path, hit_line)
            for _name, summary in leak_summaries
            for hit_line, _sink in summary.unconditional}
        for hit in head_hits:
            # Only top-level leaks in the included file are enabled
            # by including it; an unused function definition is not.
            if hit["path"] in visited and (
                    hit["path"], hit["line"]) not in definition_lines:
                report(hit["path"], hit["line"], hit["sink"])

    # --- enabling by deletion ---------------------------------------
    # deleted: {path: [(base_line_number, text), ...]}.  A guard
    # deleted above a leak that still exists at head, with no
    # equivalent guard added back in the same file, enables it.
    # Deleting a guard in a file with no remaining hit, deleting
    # the leak as well, or replacing the guard, all pass.
    for path, entries in (deleted or {}).items():
        if not path.startswith("wp-content/"):
            continue
        guards = [(number, text, _guard_line_kind(text))
                  for number, text in entries
                  if _guard_line_kind(text) is not None
                  and not any(_guard_equivalent(text, added_line)
                              for added_line
                              in added_text.get(path, []))]
        if not guards:
            continue

        def base_line(head_line):
            # Map a head line back to its approximate base line so
            # a guard deleted after the leak (a trailing return)
            # is not treated as enabling it, while a guard deleted
            # above it is, however many lines moved.
            estimate = head_line
            for _ in range(len(entries) + 2):
                mapped = head_line \
                    + sum(1 for number, _t in entries
                          if number <= estimate) \
                    - sum(1 for number in added.get(path, ())
                          if number <= head_line)
                if mapped == estimate:
                    break
                estimate = mapped
            return estimate

        def enables(head_line):
            # A permission_callback sits inside the registration
            # statement, after the line the hit is reported on, so
            # its position relative to that line proves nothing.
            return any(kind in ("permission", "disable-hook")
                       or number <= base_line(head_line)
                       for number, _text, kind in guards)

        for hit in head_hits:
            if hit["path"] == path and enables(hit["line"]):
                report(hit["path"], hit["line"], hit["sink"])
        # Guard deleted in a file that calls/references a leak
        # defined elsewhere: that call is what the guard held back.
        head_lines = files.get(path, "").splitlines()
        for name, summary in leak_summaries:
            if summary.path == path:
                continue
            reference = next(
                (i for i, raw in enumerate(head_lines, 1)
                 if re.search(r"\b" + re.escape(name) + r"\b", raw)),
                None)
            if reference is not None and enables(reference):
                for hit_line, sink in summary.unconditional:
                    report(summary.path or "?", hit_line, sink)
    return hits


# Full-tree (rollback dispatch) allowlist.  Each entry is
# (path, sink, sha256 of the normalised sink line, occurrence count,
# reason).  It applies only to --full-tree / base==head dispatch
# scans, never to a pull-request diff: touching, duplicating or
# editing an allowlisted line changes its hash or count and fails.
# Every entry is a legitimate pre-existing use reviewed in repair 12:
# a credential sent only to its own service, a secret stored
# server-side, a hashed/one-time value, or an internal call whose
# argument is an idempotency/rate-limit key, not an exposure.
_FULL_TREE_ALLOWLIST = (
    ('wp-content/plugins/chilly-chatbot/chilly-chatbot.php', 'log',
     '3f14e93d0bc7c50bbedc753091a981d74a897628a56971f798c2e3b7b68e85e7', 1,
     'internal chatbot rate-limit check'),  # line 464 at repair 12
    ('wp-content/plugins/chilly-chatbot/chilly-chatbot.php', 'log',
     '997d097c38781c1f3d76902c6dbdf0afbb127059bfee0a6d14f4dc980369fab4', 1,
     'chatbot rate-limit counter stored as transient'),  # line 444 at repair 12
    ('wp-content/plugins/chilly-chatbot/chilly-chatbot.php', 'log',
     'cd78f3c89a13a5dd810353f529643445887aa559f94ef4783511c2c327cf9963', 1,
     'configured LLM endpoint: own Authorization header plus consented question and website sources'),  # line 348 at repair 12
    ('wp-content/plugins/chilly-chatbot/chilly-chatbot.php', 'log',
     'f079eb024a15ba5a559f68f6831f112d53ca03db2aa74400f76d4157251ec912', 1,
     'internal support-ticket creation with submitter email'),  # line 484 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '00a9025cb519fbe979dfb83e26e391c0b065bcf1da3df8ed109d59e56b02ec40', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 967 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '0371b4ba91895748a9a95b392ec6e78cc761c20caa05869f09570175bac87d5f', 1,
     'owner marketing-email opt-in preference meta'),  # line 3726 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '17795434b2e348056a7461cb5855ef1a8bebe4a934bdb4c09da53f923ab8eec8', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 893 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '25309dfb1bbbfd64e4284aad30ca696b83261b75ae581d07cceb664b633ccb72', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 892 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '256b93a53b7ec57cda8dee5d09ee531c40f509e907741532887ce50f2925dc23', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 904 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '2b17af8fbdfc517ad06f364983fe97b8b73b28c54394af0d582bf2c401d4e4dc', 1,
     'server-side catalogue sync storing private supplier/retail meta'),  # line 1885 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '3112cd8cf4ede3318f4ca5e95ff05efb48c1621eb169d74cc03403a8a8af4eae', 1,
     'support-ticket status/category metadata and signed redirect'),  # line 2414 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '3392d9f2285005ebd0a3028b475e4c2b05cbf8b41fa69b05e59225bbaa709c42', 1,
     'login rate-limit/atomic claim keyed by md5 of email'),  # line 2964 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '35fddd3a2b659e43d6d96e14c93b03558b74fa56492ef54db0de1d2aeb3bc17e', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 909 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '3bae86882ae64789696fa081125d450a086a4f65377f847b38718bd41cd47618', 1,
     'server-side catalogue sync storing private supplier/retail meta'),  # line 2073 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '3c47a7fdf7d2d5ab0e7231dc0dc26f0a61946802235911c3b1b657f7d71cafcc', 1,
     'support-ticket status/category metadata and signed redirect'),  # line 3687 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '3ca5c6afa5535eb85ae2f4bca0c68ac527574c199ad885c80e16eb3f9ef30c5d', 1,
     'signed httponly login-email cookie for code verification'),  # line 2936 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '3e62e53666b8b8b166c6c56b3f6f316e8efec6f0ee3dee1dc2d81d1715568c83', 1,
     'server-side catalogue sync storing private supplier/retail meta'),  # line 1579 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '4334d56e6c0e844f19856cf5d63013ef1f93a5d2f2c72fe519116dc7e255cf66', 1,
     'login code stored only as wp_hash in transient'),  # line 2933 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '566db93fbb614bac8a770b6697a353de44c254d5cf7fdd8ba39fd849f5fff5c6', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 851 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '56e262524d1d41fbb8fdaf579b3682a50d2aca824f6eb662fec5e60685de6d7b', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 955 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '5dfe2a6ba7ef23b982eb9f9eb1b89e362b7b896a89fef088ba2b075c5f1dba91', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 910 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '62d30534805c77342fd886ea3fb6d46a8d1429c16d9fb4f6a657b3faea895d5b', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 908 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '73883ca07c466581f281555683a874a95a240a7feb7676c56df77c2b6966d91e', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 894 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '752815402ec737e400c79c9b30d955207e7ee0772f13ac01e50a2e7902d5fc76', 2,
     'signed eSIMAccess catalogue request to supplier API with own credentials'),  # line 1808 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '90427ad4ff1578140a7c82d404bd4d79a7a2ff92894af2e186a78f85bd8da8b1', 1,
     'one-time login code mailed to its owner'),  # line 2934 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     '9daa092c8d4e46d0a401d754e2eb9fb8de9b13eff1072532e4f410303e6767a7', 1,
     'login rate-limit/atomic claim keyed by md5 of email'),  # line 2929 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'b0101fa8bafa0591d25b96afce874ba0b53c7009067a1d0b62d19a3dfcee5e28', 1,
     'login rate-limit/atomic claim keyed by md5 of email'),  # line 2959 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'b2d7fd68a6c7cb26855e91d68b2727172d0cd4ab7db6089e5c33fb4e69772a4c', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 890 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'bf68e65e0a6280741f76fc8b64991c6375bc1f3542b7b2439de49dc0afb39da8', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 889 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'c0505041ca314041f5d5773ccd37f75c61072d02fc71e5e546f99103e779e4bd', 1,
     'support-ticket status/category metadata and signed redirect'),  # line 2415 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'c6a79c47f8072efdee3585b7ee22ec0e0a0ec4e1b49babdb223d7205433b80fd', 3,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 919 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'cb0b80e510643bea67de643ddd0cb94382dfb8a4af4f3a95a66f279aa7a50872', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 902 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'd3ff45a97696e9052aa62af03d33c5c800451c99394796f58def9954389dceeb', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 888 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'd4bc9173064352e14fce55cd51dd0592bd7a52688501ce0ab615c8fa560675c8', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 956 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'd8207de12b5ec56c60e9a6d704c7c13aefa482fed35b210b204d38a94d0bf07d', 1,
     'support-ticket status/category metadata and signed redirect'),  # line 3684 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'dac92068eb0fdd87d7222fba6f5525a1565ac34f6a8f043e759f8da22da0ff54', 1,
     'support-ticket status/category metadata and signed redirect'),  # line 3686 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'dbc46f7d58c5136eccd7f31c51aaf34e6a35c487eeb1c836f37e5469a72af854', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 968 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'e341eb457d1a4cfce1c6005f8365d3f48f9063338df16aa584882d0674603e56', 1,
     'signed eSIMAccess catalogue request to supplier API with own credentials'),  # line 1393 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'e344898204ab1e504a7f8b83f9a20e1f9dc17257f530e9d0d2b785808b25a4f1', 1,
     'login rate-limit/atomic claim keyed by md5 of email'),  # line 2969 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'ed7a6cdd70e5ebeafc5577759ac75dd45006d2759483bcc8a256a967b3bb5246', 1,
     'support-ticket status/category metadata and signed redirect'),  # line 3685 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'ef004f49fc1f2a15ea99387c53ec42b3e5a04f9ba50b2d9389cf94ea234f1355', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 891 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'f7c404bb9da5e24a4c916518eaa1f85bea18bf67f758c4439c64cc16e1b308e2', 1,
     'internal wallet ledger/audit call; idempotency key and cents stored server-side'),  # line 689 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'log',
     'fb2da953c11a05ef86b66301b4d54172907eee298ec5a55dc9d2c0dc439b757a', 1,
     'support-ticket status/category metadata and signed redirect'),  # line 2418 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'screen',
     '0811b17a8ad9e919d1cfbe47024db3e5a41bbf85d91c497d7cd0211f72ab62a7', 1,
     'dry-run store simulation form token/shortcode HTML'),  # line 3310 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'screen',
     '20768476550a869945cf1a14c9987ae82d9917cd0cc1019c141c53061394f17f', 1,
     'destination shortcode retail plan HTML'),  # line 4498 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'screen',
     '3a78f6e004029ea22899847b97f0dedc6df12d9992c5d46bfc6e05a2837bddd4', 1,
     'login shortcode form; owner email field only'),  # line 2905 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'screen',
     '660378a89274643cc5258cfc1fa76c1eacadc2a8aff2e813e4a3987d27c303ff', 1,
     'dry-run store simulation form token/shortcode HTML'),  # line 3316 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'screen',
     'c748ec1fa3f39514b3992d9cb12c49869dda40e059d65847dc814194f01212f8', 1,
     'login shortcode form; owner email field only'),  # line 2920 at repair 12
    ('wp-content/plugins/example-hello-v2/example-hello-v2.php', 'screen',
     'fb1620d214576adaf8485dc8d239aaac944543964f0f0e063e4d514655f95358', 1,
     'destination shortcode retail plan HTML'),  # line 4497 at repair 12
    ('wp-content/plugins/example-hello-v2/src/FactoryDashboard.php', 'log',
     '01778f4c6e229a7761c9a6fbdd90ec62f33e884761fb68e3b09fd866b55f31e7', 1,
     'deploy-ensure one-time token file read/hook, compared server-side, never output'),  # line 493 at repair 12
    ('wp-content/plugins/example-hello-v2/src/FactoryDashboard.php', 'log',
     'f54d28690dc78348eab77d5520ee2e6352c2bb6070e6d2cb46b7b407d4d8565d', 1,
     'deploy-ensure one-time token file read/hook, compared server-side, never output'),  # line 525 at repair 12
    ('wp-content/themes/chilly-lean/functions.php', 'screen',
     'd13430dba797d7748a50da003cbb6114f47ef3b937a4690233d4421e8a96ba28', 1,
     'retail plan shortcode HTML from published products'),  # line 368 at repair 12
    ('wp-content/themes/chilly-lean/patterns/destination-picker.php', 'screen',
     '50ce2e2b4fbd572e704b1b55484b879276faf75202ffd4855aa1bcaa697e76d6', 1,
     'retail plan shortcode HTML from published products'),  # line 8 at repair 12
)


def _sink_line_hash(files, hit):
    import hashlib
    lines = files.get(hit["path"], "").splitlines()
    if not 1 <= hit["line"] <= len(lines):
        return ""
    normalised = " ".join(lines[hit["line"] - 1].split())
    return hashlib.sha256(normalised.encode()).hexdigest()


def _apply_full_tree_allowlist(files, hits,
                               allowlist=_FULL_TREE_ALLOWLIST):
    """Return (kept_hits, allowed_hits).  Count-aware: an entry
    allows exactly its recorded number of identical sink lines."""
    from collections import Counter
    remaining = Counter((path, sink, digest)
                          for path, sink, digest, count, _reason
                          in allowlist
                          for _ in range(count))
    kept, allowed = [], []
    for hit in hits:
        key = (hit["path"], hit["sink"], _sink_line_hash(files, hit))
        if remaining.get(key, 0) > 0:
            remaining[key] -= 1
            allowed.append(hit)
        else:
            kept.append(hit)
    return kept, allowed


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument("--base", required=True)
    ap.add_argument("--head", required=True)
    ap.add_argument("--labels", default="")
    ap.add_argument("--secrecy-only", action="store_true",
                    help="deploy gate: scan leaks, skip label rule")
    ap.add_argument("--full-tree", action="store_true",
                    help="scan whole deployable tree, report every hit")
    ap.add_argument("--changed-dependents", action="store_true",
                    help="changed files plus dependents (the default): "
                         "scan the whole deployable tree as context, "
                         "report hits the change touches or creates")
    a = ap.parse_args(argv)
    try:
        names = [n for n in _git("diff", "--name-only", "-z",
                                 a.base, a.head).split("\0") if n]
        diff = _git("diff", "--unified=0", a.base, a.head)
    except subprocess.CalledProcessError as exc:
        print(f"money-secrecy-gate: FAIL unknown diff: {exc}")
        return 1
    added, deleted, current, current_old = {}, {}, None, None
    old_line = None
    for line in diff.splitlines():
        if line.startswith("--- a/"):
            current_old = line[6:]
            deleted.setdefault(current_old, [])
        elif line.startswith("--- "):
            current_old = None
        elif line.startswith("+++ b/"):
            current = line[6:]
            added.setdefault(current, set())
        elif line.startswith("+++ "):
            current = None
        elif line.startswith("@@"):
            m = re.search(r"-(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))?",
                          line)
            if m:
                old_line = int(m.group(1))
                if current:
                    first = int(m.group(3))
                    count = int(m.group(4) or 1)
                    added[current].update(range(first, first + count))
        elif line.startswith("-") and current_old \
                and old_line is not None:
            # Deleted line with its base line number: removing a
            # guard above a pre-existing leak is an enabling change
            # even though nothing was added.
            deleted[current_old].append((old_line, line[1:]))
            old_line += 1
    try:
        changed_files = _read_files(names)
        context_names = sorted(set(names) | set(_deployable_names()))
        files = _read_files(context_names)
    except (OSError, UnicodeDecodeError) as exc:
        print(f"money-secrecy-gate: FAIL unreadable {exc}")
        return 1
    tier, reasons = classify(names, "\n".join(changed_files.values()))
    # Rollback dispatch has no before sha, so the workflow passes
    # base == head.  That must never be an empty-diff PASS on a
    # leaking tree: it is a full-tree secrecy scan of the exact ref
    # being redeployed, with only the narrow documented allowlist
    # for legitimate pre-existing uses.  A clean rollback passes; a
    # leaking ref fails.
    try:
        same_commit = _git("rev-parse", a.base).strip() == \
            _git("rev-parse", a.head).strip()
    except subprocess.CalledProcessError:
        same_commit = a.base == a.head
    allowed = []
    if a.full_tree or same_commit or not names:
        _analyzer, all_hits = _scan(files, {})
        hits, allowed = _apply_full_tree_allowlist(files, all_hits)
        if allowed:
            print(f"money-secrecy-gate: full-tree allowlist applied "
                  f"to {len(allowed)} legitimate pre-existing "
                  f"use(s); see _FULL_TREE_ALLOWLIST reasons")
    else:
        # Changed + dependents: unchanged files are scanned as
        # context so a source added in one file fails at a sink in
        # another (and the reverse).  A hit is reported when the
        # change touches its sink or source line, when it is new
        # against the base tree, or when the change adds the call
        # or hook that enables it.  Pre-existing untouched hits in
        # unchanged files do not block an unrelated change; the
        # strict every-hit mode is --full-tree.
        analyzer, head_hits = _scan(files, {})
        hits = [h for h in head_hits
                if h["line"] in added.get(h["path"], set())
                or h["source_line"] in added.get(
                    h.get("source_path", h["path"]), set())]
        try:
            base_files = _base_files(a.base, names)
        except subprocess.CalledProcessError as exc:
            print(f"money-secrecy-gate: FAIL unknown base tree: {exc}")
            return 1
        _base_analyzer, base_hits = _scan(base_files, {})
        from collections import Counter
        base_counts = Counter((h["path"], h["sink"]) for h in base_hits)
        head_counts = Counter((h["path"], h["sink"]) for h in head_hits)
        seen = {(h["path"], h["line"], h["sink"]) for h in hits}
        for key, count in head_counts.items():
            excess = count - base_counts.get(key, 0)
            for hit in head_hits:
                if excess <= 0:
                    break
                if (hit["path"], hit["sink"]) == key and (
                        hit["path"], hit["line"], hit["sink"]) not in seen:
                    hits.append(hit)
                    seen.add((hit["path"], hit["line"], hit["sink"]))
                    excess -= 1
        for hit in _enabling_hits(analyzer, files, added, head_hits,
                                  deleted):
            key = (hit["path"], hit["line"], hit["sink"])
            if key not in seen:
                hits.append(hit)
                seen.add(key)
    ok = not hits
    labels = () if a.secrecy_only else tuple(
        x for x in a.labels.split(",") if x)
    if not a.secrecy_only and tier == "high" \
            and "policy-approved" not in labels:
        ok = False
        reasons.append("high-risk-without-policy-approved:"
                       "independent review and security PASS on exact "
                       "head required before auto-merge")
    print(f"money-secrecy-gate: tier={tier} reasons={reasons}")
    for h in hits:
        print(f"::error::sensitive value reaches {h['sink']} at "
              f"{h['path']}:{h['line']} (source "
              f"{h.get('source_path', h['path'])}:{h['source_line']})")
    print("money-secrecy-gate:", "PASS" if ok else "FAIL")
    return 0 if ok else 1


if __name__ == "__main__":
    sys.exit(main())
