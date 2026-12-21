#!/usr/bin/env python3
"""Ask Check Decide Save Pick at every gate (policy/gates.json).
ASK = what question must this gate answer, who/what is asked, exact head/story named.
CHECK = evidence checked; unknown stays unknown; stale head does not count.
DECIDE = PASS / FAIL-repair / PARK-decision / DISCARD-rewrite.
SAVE = record saved where, with ids/links, no secret values.
PICK = next action picked, named owner/lane, no idle blocked work. Fail closed.
DEF-028 trust boundary (Story 23 lesson, no forgery-spelling arms
race): this policy file and contract checker are record-keeping,
NOT proof. Proof is only green CI plus independent reviewer and
security verdicts bound to the exact head, checked outside the repo
files a builder can edit. The dashboard therefore never renders
PASS from a repo/snapshot file: gate status is unknown or stale
only, with the Ask/Check/Decide/Save/Pick record shown as text.
The validator checks the record is complete and structurally exact
(no unknown keys, no raw HTML hiding a contract section); it does
not and cannot prove the words are true."""
import json, pathlib, re, subprocess, sys
ROOT = pathlib.Path(__file__).resolve().parents[2]
GATE_IDS = ["contract", "build-local-verify", "ci-anti-gaming", "reviewer", "security",
            "policy-label", "merge", "staging-deploy", "smoke", "qa-4-views",
            "phone-acceptance", "metrics-policy-update"]
FIELDS = ("ask", "check", "decide", "save", "pick")
OUTCOMES = ("PASS", "FAIL-repair", "PARK-decision", "DISCARD-rewrite")
FULL_HEAD = re.compile(r"^[0-9a-f]{40}$")
# Phrases that weaken a gate no matter where they appear in the policy.
WEAKENING = (r"never park", r"(?<!never )auto-approve[^.;]*\b(money|live|secrets?)\b",
             r"\bpass if (unknown|stale|money|live|secrets?)\b",
             r"\b(unknown|stale)[^.]*\b(counts as|is|equals) pass\b",
             r"without (reviewer|security)", r"no (reviewer|security) (needed|required)")
def _words(text):
    return re.findall(r"[a-z][a-z'-]*", str(text).lower())
def _meaningful(text, anchors, label, errors):
    """Reject gibberish: enough distinct real words plus field anchors."""
    words = _words(text)
    if len(words) < 6 or len(set(words)) < 5:
        errors.append(f"{label} missing/short/gibberish")
    low = str(text).lower()
    for group in anchors:
        if not any(a in low for a in group):
            errors.append(f"{label} missing anchor {'/'.join(group)}")
FIELD_ANCHORS = {
    "ask": [("ask",), ("story", "head", "gate"), ("?",)],
    "check": [("check",), ("unknown", "stale", "evidence", "verdict", "exact", "head", "result", "metrics", "defect")],
    "save": [("save",), ("no secret", "ids", "links", "record", "comment", "snapshot", "pull request", "dashboard", "metrics", "evidence", "report", "issue")],
    "pick": [("pick",), ("owner", "lane", "park", "discard", "repair", "merge", "next")],
}
def _decide_text_ok(text, label, errors):
    _meaningful(text, [("pass",)], label, errors)
    for o in OUTCOMES:
        if o not in str(text): errors.append(f"{label} missing {o}")
    # PASS clause (before first ';') may not name a parked/unknown
    # condition: PASS on unknown/stale/money/live/secrets/big is a
    # contradiction in the record itself, whatever the wording after.
    if re.search(r"\b(unknown|stale|money|live|secrets?|big)\b",
                 str(text).split(";")[0], re.I):
        errors.append(f"{label} PASS clause must not cover unknown/stale/money/live/secrets/big")
    if "PARK-decision if money, live, secrets or big" not in str(text):
        errors.append(f"{label} must park money/live/secrets/big for Sohail")
    if not re.search(r"FAIL-repair (if|on)\b", str(text)) or "DISCARD-rewrite if" not in str(text):
        errors.append(f"{label} FAIL/DISCARD must be conditional, never inverted")
def validate(data):
    if not isinstance(data, dict): return ["gates policy is not an object"]
    errors = []
    if set(data) != {"version", "rule", "definitions", "decide_rules", "gates"}:
        errors.append("gates policy keys must be exactly version/rule/definitions/decide_rules/gates")
    if data.get("version") != 1: errors.append("gates policy version must be 1")
    rule = data.get("rule")
    if not isinstance(rule, str) or "unknown never pass" not in rule.lower() \
            or "no secret" not in rule.lower():
        errors.append("rule must state unknown never PASS and no secret values")
    defs, rules = data.get("definitions"), data.get("decide_rules")
    if not isinstance(defs, dict): errors.append("definitions missing/not an object"); defs = {}
    if not isinstance(rules, dict): errors.append("decide_rules missing/not an object"); rules = {}
    if isinstance(defs, dict) and set(defs) != set(FIELDS):
        errors.append("definitions keys must be exactly ask/check/decide/save/pick")
    if isinstance(rules, dict) and set(rules) != set(OUTCOMES):
        errors.append("decide_rules keys must be exactly the four outcomes")
    for k in FIELDS:
        v = defs.get(k)
        if not isinstance(v, str): errors.append(f"definition {k} missing"); continue
        anchors = {"ask": [("ask",), ("exact head", "story")],
                   "check": [("check",), ("unknown",), ("stale",)],
                   "decide": [("decide",), ("pass",), ("park-decision",)],
                   "save": [("save",), ("no secret",)],
                   "pick": [("pick",), ("owner", "lane")]}[k]
        _meaningful(v, anchors, f"definition {k}", errors)
    rule_anchors = {
        "PASS": [("green",), ("reviewer pass",), ("security pass",),
                 ("exact head",), ("auto-approve",)],
        "FAIL-repair": [("unknown",), ("stale",), ("never pass",)],
        "PARK-decision": [("money",), ("live",), ("secrets",), ("sohail",),
                          ("never auto-approve",)],
        "DISCARD-rewrite": [("discard",), ("rewrite",)]}
    for o in OUTCOMES:
        v = rules.get(o)
        if not isinstance(v, str): errors.append(f"decide rule {o} missing"); continue
        _meaningful(v, rule_anchors[o], f"decide rule {o}", errors)
    if re.search(r"\b(money|live|secrets?|big)\b", str(rules.get("PASS", "")), re.I):
        errors.append("PASS rule must not auto-approve money/live/secrets/big")
    gates = data.get("gates")
    if not isinstance(gates, list): return errors + ["gates list missing"]
    ids = [g.get("id") if isinstance(g, dict) else None for g in gates]
    if ids != GATE_IDS: errors.append(f"gate ids must be exactly {GATE_IDS}, got {ids}")
    for g in gates:
        if not isinstance(g, dict): errors.append("gate is not an object"); continue
        if set(g) != {"id", *FIELDS}:
            errors.append(f"gate {g.get('id', '?')} keys must be exactly id+ask/check/decide/save/pick")
        for k in FIELDS:
            v = g.get(k)
            if not isinstance(v, str):
                errors.append(f"gate {g.get('id', '?')} field {k} missing"); continue
            if k == "decide": _decide_text_ok(v, f"gate {g.get('id', '?')} decide", errors)
            else: _meaningful(v, FIELD_ANCHORS[k], f"gate {g.get('id', '?')} {k}", errors)
    texts = [str(rule)] + [str(v) for v in list(defs.values()) + list(rules.values())]
    texts += [str(g.get(k, "")) for g in gates if isinstance(g, dict) for k in FIELDS]
    for pat in WEAKENING:
        if any(re.search(pat, t.lower()) for t in texts):
            errors.append(f"weakening phrase forbidden: {pat}")
    return errors
def decide(evidence, head=None, exact_head=None, needs_sohail=False,
           fixable=True, risk_flags=()):
    """One DECIDE. PASS only on PASS evidence at the full exact head.
    Money/live/secrets/big (or any unknown risk flag) parks for Sohail."""
    flags = {str(f).lower() for f in (risk_flags or ())}
    if needs_sohail or flags: return "PARK-decision"
    if evidence == "PASS" and isinstance(head, str) \
            and FULL_HEAD.match(head) and head == exact_head:
        return "PASS"
    if evidence == "FAIL" and not fixable: return "DISCARD-rewrite"
    return "FAIL-repair"  # red, missing, unknown or stale: never PASS
CONTRACT_ANCHORS = {
    "ASK": [("story", "head", "question", "asked")],
    "CHECK": [("evidence", "exact", "unknown", "stale")],
    "DECIDE": [("pass",), ("fail-repair", "park-decision")],
    "SAVE": [("no secret",), ("record", "comment", "snapshot", "metrics", "defects", "ids", "links")],
    "PICK": [("owner", "lane"), ("next", "merge", "repair", "park", "discard", "deploy")],
}
def _visible(text):
    """Strip non-rendered regions in document order: HTML comments,
    fenced code, pre/script/style/textarea. A fake ACDSP section
    hidden in any of them must not count; unterminated fails closed."""
    out, errors, i, n = [], [], 0, len(text)
    fence = re.compile(r" {0,3}(`{3,}|~{3,})([^\n]*)(?:\n|$)")  # at line start
    raw = re.compile(r"<(pre|script|style|textarea)\b[^>]*>", re.I)
    while i < n:
        end, label = None, None
        if i == 0 or text[i - 1] == "\n":
            m = fence.match(text, i)
            if m and not (m.group(1)[0] == "`" and "`" in m.group(2)):
                ch, ln = m.group(1)[0], len(m.group(1))
                close = re.search(rf"(?m)^ {{0,3}}{re.escape(ch)}{{{ln},}}[ \t\r]*(?:\n|$)",
                                  text[m.end():])
                end = m.end() + close.end() if close else n
                label = None if close else "unterminated code fence"
        if end is None and text.startswith("<!--", i):
            if text.startswith("<!-->", i): end = i + 5
            elif text.startswith("<!--->", i): end = i + 6
            else:
                stops = [j for j in (text.find("-->", i + 4),
                                     text.find("--!>", i + 4)) if j >= 0]
                if stops:
                    j = min(stops); end = j + (4 if text.startswith("--!>", j) else 3)
                else: end, label = n, "unterminated HTML comment"
        if end is None and text[i] == "<":
            m = raw.match(text, i)
            if m:
                close = re.search(rf"</{m.group(1)}\s*>", text[m.end():], re.I)
                end = m.end() + close.end() if close else n
                label = None if close else f"unterminated <{m.group(1).lower()}>"
        if end is None:
            out.append(text[i]); i += 1
        else:
            if label: errors.append(label + ": hidden text cannot carry the ACDSP section")
            out.append("\n" if "\n" in text[i:end] else " "); i = end
    return "".join(out), errors
def contract_errors(text, filename=None):
    """Changed story contract: ACDSP section bound to its own story.
    Lines outside the section, hidden (comment/fence/pre) sections,
    gibberish, duplicates and a section copied from another story
    all fail. Old contracts are not rechecked (changed files only)."""
    text, errors = _visible(str(text or ""))
    if errors: return errors
    # No raw HTML in a contract at all (any tag, hidden or not):
    # enumerating non-rendered tags is the Story 23 arms race. The
    # ACDSP record is plain rendered markdown or it does not count.
    if re.search(r"<[a-zA-Z/][^>]*>", text):
        return ["raw HTML in contract: ACDSP section must be plain rendered markdown, no HTML tags"]
    heads = list(re.finditer(r"(?im)^#{1,3}\s*ask check decide save pick\s*:?\s*$", text))
    if len(heads) != 1:
        return ["missing or duplicate Ask Check Decide Save Pick section"]
    rest = text[heads[0].end():]
    nxt = re.search(r"(?m)^#{1,3}\s", rest)
    section = rest[:nxt.start()] if nxt else rest
    if "policy/gates.json" not in section:
        errors.append("ACDSP section must reference policy/gates.json")
    m = re.search(r"(?:STORY|SPEC)-(\d+)-", str(filename or ""))
    if not m:
        return ["contract filename must name its story: stories/STORY-N-slug.md or specs/SPEC-N-slug.md"]
    story_no = m.group(1)
    asks = [" ".join(a.split()) for a in re.findall(r"(?ims)^story ask:\s*(.+?)(?=^-\s|\Z)", section)]
    if len(asks) != 1:
        errors.append("missing or duplicate story-specific 'Story ask:' line in section")
    else:
        _meaningful(asks[0], [("story",)], "story ask", errors)
        named = re.search(r"(?i)\bstory[ -]?(\d+)\b", asks[0])
        if not named: errors.append("story ask must name its story number")
        elif story_no and named.group(1) != story_no:
            errors.append(f"story ask names story {named.group(1)}, file is story {story_no} (copied section?)")
    seen = []
    for k in ("ASK", "CHECK", "DECIDE", "SAVE", "PICK"):
        lines = re.findall(rf"(?im)^-\s*{k}:\s*(.+)$", section)
        if len(lines) != 1:
            errors.append(f"missing or duplicate '- {k}:' line in section"); continue
        _meaningful(lines[0], CONTRACT_ANCHORS[k], f"- {k}:", errors)
        seen.append(re.sub(r"\s+", " ", lines[0].strip().lower()))
    if len(seen) != len(set(seen)): errors.append("ACDSP lines must be distinct")
    return errors
def gate_status(policy, evidence):
    """Dashboard rows: ACDSP record text only, status always unknown.
    A snapshot/repo file is builder-editable, so it can never prove
    PASS (or FAIL/PARK); exact-head run/verdict ids in the detail are
    a record to check on GitHub, not proof. Unknown/stale only."""
    if validate(policy): return None
    rows = []
    for g in policy["gates"]:
        ev = (evidence or {}).get(g["id"], ("unknown", "no source"))
        detail = ev[1] if len(ev) > 1 else "no source"
        rows.append({**g, "state": "unknown", "detail": str(detail),
                     "decision": "unknown (not PASS)"})
    return rows
CANONICAL = re.compile(r"^(stories/STORY-\d+-[a-z0-9][a-z0-9-]*\.md|specs/SPEC-\d+-[a-z0-9][a-z0-9-]*\.md)$")
def _contract_like(path):
    return path.startswith(("stories/", "specs/"))
def changed_contract_errors(base, head, root="."):
    """DEF-028: every contract-like change between base and head.
    Deleted/renamed-away/non-canonical contracts fail; filenames with
    spaces are parsed NUL-delimited, never word-split or skipped."""
    if not (FULL_HEAD.match(str(base)) and FULL_HEAD.match(str(head))):
        return ["changed contracts need full base and head shas"]
    r = subprocess.run(["git", "-C", str(root), "diff", "--name-status",
                        "-z", "-M", base, head], capture_output=True, text=True)
    if r.returncode: return [f"git diff failed: {r.stderr.strip()[:200]}"]
    parts, entries, i = r.stdout.split("\0"), [], 0
    while i < len(parts) and parts[i]:
        status = parts[i]; i += 1
        if status[0] in "RC":
            entries.append((status, parts[i], parts[i + 1])); i += 2
        else:
            entries.append((status, None, parts[i])); i += 1
    errors = []
    for status, old, new in entries:
        for path in (old, new):
            if path in ("policy/gates.json", "scripts/factory/gates.py") \
                    and status[0] in "DR":
                errors.append(f"{path} deleted/renamed: gate validator/policy must stay")
        if status[0] == "D":  # D entries carry the path in `new`, old=None
            if new and _contract_like(new):
                errors.append(f"contract {new} deleted: contracts cannot be removed")
            continue
        if old and status[0] == "R" and _contract_like(old):
            same_story = bool(new and CANONICAL.match(new)
                and re.search(r"-(\d+)-", old) and re.search(r"-(\d+)-", new)
                and re.search(r"-(\d+)-", old).group(1) == re.search(r"-(\d+)-", new).group(1))
            if not same_story:
                errors.append(f"contract {old} renamed away ({status} -> {new})")
                continue
        if not new or not _contract_like(new):
            continue
        if not CANONICAL.match(new):
            errors.append(f"non-canonical contract path {new}: use stories/STORY-N-slug.md or specs/SPEC-N-slug.md")
            continue
        p = pathlib.Path(root) / new
        if p.is_symlink() or not p.is_file():
            errors.append(f"changed contract {new} missing or symlink"); continue
        errors += [f"{new}: {e}" for e in contract_errors(p.read_text(), new)]
        if new.startswith("specs/"):
            chk = pathlib.Path(__file__).parent / "check_contract.py"
            r2 = subprocess.run([sys.executable, str(chk), "--acdsp", "--root", str(root), new],
                                capture_output=True, text=True, cwd=str(root))
            if r2.returncode:
                errors.append(f"{new}: check_contract --acdsp failed: {r2.stdout.strip()[:300]}")
    return errors
def main(argv=None):
    argv = list(sys.argv[1:] if argv is None else argv)
    if argv[:1] == ["contract"]:
        if not argv[1:]: errors = ["contract mode needs at least one file"]
        else:
            errors = []
            for n in argv[1:]:
                p = pathlib.Path(n)
                if p.is_symlink() or not p.is_file():
                    errors.append(f"{n}: missing or symlink")
                else:
                    errors += [f"{n}: {e}" for e in contract_errors(p.read_text(), n)]
    elif argv[:1] == ["changed"]:
        errors = changed_contract_errors(argv[1], argv[2]) if len(argv) == 3 \
            else ["changed mode needs BASE HEAD full shas"]
    else:
        try: errors = validate(json.loads((ROOT / "policy/gates.json").read_text()))
        except Exception as exc: errors = [f"policy/gates.json unreadable: {exc}"]
    for e in errors: print(f"gates FAIL: {e}")
    print("gates record complete: 12 gates ask/check/decide/save/pick "
          "(record-keeping, not proof)"
          if not errors else f"gates FAIL ({len(errors)})")
    return 1 if errors else 0
if __name__ == "__main__": sys.exit(main())
