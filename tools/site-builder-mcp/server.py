#!/usr/bin/env python3
"""Chilly Site Builder MCP server (Story 117).

Typed, guarded tools that project only native WordPress block-theme
capability for the chilly-vanilla theme: theme.json tokens,
templates, template parts, patterns, global and block styles,
DESIGN.md validation, preview screenshot trigger and Git rollback
planning.

Guardrails, enforced in code, not in prose:
- Test2 only. Live hosts are refused. No direct live edits.
- Every write lands in the local Git working tree only. This server
  never commits, pushes, merges, deploys or calls WordPress.
  Changes still go through branch, pull request, CI, independent
  reviewer and security verdicts, Playwright QA and staging smoke.
- Writes are dry-run by default. Applying needs dry_run=false and
  confirm="APPLY_TO_WORKING_TREE", and is refused unless a named
  non-main story branch is proven in a Git worktree whose root is
  exactly this repo. Detached HEAD and no-Git both fail closed.
- Only wp-content/themes/chilly-vanilla is writable. The parked
  chilly-lean theme is read-only here. Path traversal is refused.
- Token values must be hex colours. Raw colours outside token
  declarations fail validation. Template, part and pattern content
  is allowlist-validated native block markup, size-capped: no
  script, iframe, form or event-handler attributes, no
  javascript: or data: URLs. Patterns carry the required PHP
  header comment plus block markup, with one exact exception
  per DEF-077: at most one wp:html do_shortcode echo of an
  allowlisted shortcode. Every other PHP or wp:html shape is
  refused.
  Style values are validated recursively, nested objects included,
  and custom CSS (styles.css) is refused.
- Preview is a plan only: it queues nothing and says so.
- A failed validation after a write restores the previous file.

Protocol: MCP over stdio, newline-delimited JSON-RPC 2.0.
Usage: server.py --repo /path/to/chilly-factory-lean
"""
from __future__ import annotations

import argparse
import html as html_lib
from html.parser import HTMLParser
import json
import os
import re
import subprocess
import sys
from pathlib import Path
from urllib.parse import urlparse

THEME = "chilly-vanilla"
TOKENS = [
    "canvas", "surface", "surface-soft", "surface-hover", "ink",
    "muted", "line", "accent", "accent-ink",
]
NAME_RE = re.compile(r"^[a-z0-9][a-z0-9-]{0,63}$")
HEX_RE = re.compile(r"^#[0-9a-fA-F]{6}$")
RAW_COLOUR_RE = re.compile(r"#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(")
# Allowlist, not denylist (repair of reviewer/security FAIL on
# PR 183): only these native blocks, tags, attributes and plugin
# shortcodes may appear in template, part or pattern content.
# wp:html is refused except the one exact DEF-077 pattern
# shortcode echo, so raw HTML cannot smuggle event handlers or
# dangerous URLs past the block allowlist.
ALLOWED_BLOCKS = {
    "group", "columns", "column", "heading", "paragraph", "buttons",
    "button", "navigation", "navigation-link", "site-title",
    "site-tagline", "search", "query", "post-template", "post-title",
    "post-excerpt", "query-no-results", "post-content", "term-title",
    "term-description", "spacer", "separator", "details", "list",
    "list-item", "image", "template-part", "pattern", "shortcode",
    "woocommerce/product-price", "woocommerce/store-notices",
    "woocommerce/mini-cart",
}
ALLOWED_TAGS = {
    "div", "main", "header", "footer", "section", "article", "nav",
    "h1", "h2", "h3", "h4", "h5", "h6", "p", "a", "span", "ul",
    "ol", "li", "strong", "em", "small", "details", "summary",
    "img", "br", "hr", "figure", "figcaption", "blockquote",
}
ALLOWED_ATTRS = {
    "class", "id", "href", "src", "alt", "title", "role", "lang",
    "dir", "tabindex", "hidden", "open", "width", "height",
    "loading", "decoding", "aria-label", "aria-hidden",
    "aria-current", "aria-pressed", "aria-expanded", "aria-controls",
}
ALLOWED_SHORTCODES = {
    "chilly_destination_search", "chilly_popular_destinations",
    "chilly_destinations", "chilly_destination",
    "chilly_plan_picker", "chilly_plan_fine_print",
    "chilly_plan_purchase", "chilly_theme_toggle", "chilly_locale_controls",
    "chilly_cart_link",
}
BLOCK_COMMENT_RE = re.compile(
    r"<!--\s*(/?)wp:([a-z][a-z0-9/-]*)\s*(\{.*?\})?\s*(/?)-->", re.S)
STYLE_TOP_KEYS = {
    "color", "typography", "spacing", "border", "shadow", "outline",
    "dimensions", "elements", "blocks", "filter",
}
STYLE_KEY_RE = re.compile(r"^[a-zA-Z][a-zA-Z0-9/_-]*$")
STYLE_VALUE_RE = re.compile(r"^[a-zA-Z0-9\s.,%()|:/_+'\"-]+$")


def _safe_url(value: str) -> bool:
    text = html_lib.unescape(str(value)).strip()
    compact = re.sub(r"[\x00-\x20]+", "", text).lower()
    if compact.startswith(("javascript:", "vbscript:", "data:")):
        return False
    if text.startswith(("/", "#")):
        return not text.startswith("//")
    parsed = urlparse(text)
    return parsed.scheme in ("https", "mailto", "tel") and bool(
        parsed.netloc or parsed.path)


class _MarkupCheck(HTMLParser):
    """Tag and attribute allowlist over the rendered HTML half."""

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.errors: list[str] = []

    def handle_starttag(self, tag, attrs):
        self._check(tag, attrs)

    def handle_startendtag(self, tag, attrs):
        self._check(tag, attrs)

    def _check(self, tag, attrs):
        if tag not in ALLOWED_TAGS:
            self.errors.append(f"tag <{tag}> is not allowlisted")
        for name, value in attrs:
            if name not in ALLOWED_ATTRS:
                self.errors.append(
                    f"attribute {name!r} on <{tag}> is not allowlisted")
            elif name in ("href", "src") and not _safe_url(value or ""):
                self.errors.append(f"unsafe {name} URL on <{tag}>")


def _check_block_attrs(node, errors: list[str]) -> None:
    if isinstance(node, dict):
        for key, value in node.items():
            if key in ("style", "css"):
                errors.append(f"block attribute {key!r} is refused")
            _check_block_attrs(value, errors)
    elif isinstance(node, list):
        for value in node:
            _check_block_attrs(value, errors)
    elif isinstance(node, str):
        compact = re.sub(r"[\x00-\x20]+", "",
                         html_lib.unescape(node)).lower()
        if ("javascript:" in compact or "vbscript:" in compact
                or "data:text" in compact or "<" in node
                or "url(" in compact):
            errors.append("unsafe block attribute value refused")


def validate_block_markup(content: str, folder: str, name: str) -> None:
    """Raise GuardError unless content is allowlisted block markup.

    Patterns may carry exactly one PHP header comment (Title, Slug,
    Categories, Description, package) plus, per DEF-077, at most
    one exact wp:html do_shortcode echo of an allowlisted
    shortcode. Every other <? sequence, in any folder, is
    executable-code refusal.
    """
    body = content
    if folder == "patterns":
        match = re.match(
            r"\A<\?php\s*/\*\*(.*?)\*/\s*\?>\s*(.*)\Z",
            content, re.S)
        if not match:
            raise GuardError(
                "pattern must start with the PHP header comment and "
                "carry block markup only; executable PHP is refused")
        header, body = match.group(1), match.group(2)
        # Allowlist the header itself (reviewer FAIL 7960096331):
        # the backtracking regex can capture a comment-close /
        # call / comment-reopen shape as one big "header", which
        # WordPress would execute. Refuse comment delimiters and
        # call shapes anywhere in the captured header, and allow
        # only Title/Slug/Categories/Description/package lines
        # plus plain description continuation lines.
        if "*/" in header or "/*" in header or "<" in header:
            raise GuardError("pattern header comment shape refused")
        if re.search(r"\b(?:eval|system|exec|shell_exec|passthru|"
                     r"popen|proc_open|create_function|unserialize|"
                     r"file_put_contents|include|require)\s*\(",
                     header, re.I):
            raise GuardError("executable call shape in pattern header")
        header_line = re.compile(
            r"^(?:(?:Title|Categories|Description): "
            r"[A-Za-z0-9][A-Za-z0-9 ,.'&();/-]*"
            r"|Slug: " + re.escape(THEME) + r"/[a-z0-9][a-z0-9-]*"
            r"|@package [a-z_][a-z0-9_]*"
            r"|[A-Za-z][A-Za-z0-9 ,.'&();/-]*)$")
        for line in header.splitlines():
            text = line.strip().lstrip("*").strip()
            if text and not header_line.match(text):
                raise GuardError(f"pattern header line refused: {text!r}")
        if f"Slug: {THEME}/{name}" not in header or "Title:" not in header:
            raise GuardError(
                f"pattern header must carry Title and Slug: {THEME}/{name}")
    if folder == "patterns":
        # DEF-077: wp:shortcode inside a pattern renders raw on
        # test2 (QA 51121685982). The proven shape is wp:html with
        # one exact do_shortcode echo of an allowlisted shortcode.
        # Strip only that exact shape; every other PHP or wp:html
        # use still fails the checks below.
        echoes = re.findall(
            r"<!-- wp:html --><\?php echo do_shortcode\( ", body)
        if len(echoes) > 1:
            raise GuardError("at most one pattern shortcode echo")
        def _strip_echo(match):
            if match.group(1) not in ALLOWED_SHORTCODES:
                raise GuardError("pattern shortcode echo not allowlisted")
            return f"<!-- wp:shortcode -->[{match.group(1)}]<!-- /wp:shortcode -->"
        body = re.sub(
            r"<!-- wp:html --><\?php echo do_shortcode\( "
            r"'\[([a-z][a-z0-9_]*)\]' \); \?><!-- /wp:html -->",
            _strip_echo, body)
    if "<?" in body or "?>" in body:
        raise GuardError("PHP or processing instructions are refused")
    if re.search(r"\b(?:eval|system|exec|shell_exec|passthru|popen|"
                 r"proc_open|create_function|unserialize|"
                 r"file_put_contents|include|require)\s*\(",
                 body, re.I):
        raise GuardError("executable call shape in markup is refused")
    compact = re.sub(r"[\x00-\x20]+", "",
                     html_lib.unescape(body)).lower()
    for needle in ("javascript:", "vbscript:", "data:text/html",
                   "<script", "<iframe", "<form", "<object",
                   "<embed", "<style", "<svg", "<math"):
        if needle in compact:
            raise GuardError(f"unsafe content refused: {needle}")
    comments = re.findall(r"<!--.*?-->", body, re.S)
    blocks = BLOCK_COMMENT_RE.findall(body)
    if not blocks:
        raise GuardError("content must contain native block markup")
    if len(comments) != len(blocks):
        raise GuardError("only WordPress block comments are allowed")
    errors: list[str] = []
    for _close, block, attrs, _self in blocks:
        if block == "html":
            errors.append("wp:html raw HTML block is refused")
        elif block not in ALLOWED_BLOCKS:
            errors.append(f"block wp:{block} is not allowlisted")
        if attrs:
            try:
                _check_block_attrs(json.loads(attrs), errors)
            except ValueError:
                errors.append(f"block wp:{block} attributes are not JSON")
    for shortcode, rest in re.findall(r"\[([a-z][a-z0-9_]*)([^\]]*)\]",
                                      body):
        if shortcode not in ALLOWED_SHORTCODES or rest.strip():
            errors.append(f"shortcode [{shortcode}] is not allowlisted")
    check = _MarkupCheck()
    check.feed(BLOCK_COMMENT_RE.sub("", body))
    errors.extend(check.errors)
    if errors:
        raise GuardError("; ".join(sorted(set(errors))))


def validate_style_value(value, errors: list[str]) -> None:
    """Recursive style check: nested objects cannot bypass it."""
    if isinstance(value, dict):
        for key, item in value.items():
            if key == "css" or not STYLE_KEY_RE.match(str(key)):
                errors.append(f"style key {key!r} is refused")
            validate_style_value(item, errors)
    elif isinstance(value, list):
        for item in value:
            validate_style_value(item, errors)
    elif isinstance(value, str):
        compact = re.sub(r"[\x00-\x20]+", "", value).lower()
        if (not STYLE_VALUE_RE.match(value)
                or "url(" in compact or "javascript:" in compact
                or "expression(" in compact or "@import" in compact
                or RAW_COLOUR_RE.search(value)):
            errors.append(
                "style value refused: url, script, markup, custom "
                "CSS and raw colours outside tokens are not allowed")
    elif not isinstance(value, (int, float, bool)):
        errors.append("style value must be string, number, boolean "
                      "or object")


ALLOWED_HOSTS = {"test2.blackbyte.net", "localhost", "127.0.0.1"}
MAX_CONTENT = 65536
CONFIRM = "APPLY_TO_WORKING_TREE"


class GuardError(Exception):
    """A guardrail refused the call. The message says why."""


class SiteBuilder:
    def __init__(self, repo: Path):
        self.repo = repo.resolve()
        self.theme_dir = self.repo / "wp-content" / "themes" / THEME
        if not (self.theme_dir / "theme.json").exists():
            raise GuardError(
                f"repo has no wp-content/themes/{THEME}/theme.json: {self.repo}"
            )

    # -- guard helpers -------------------------------------------------
    def _theme_path(self, *parts: str) -> Path:
        path = (self.theme_dir.joinpath(*parts)).resolve()
        if self.theme_dir.resolve() not in path.parents and path != self.theme_dir.resolve():
            raise GuardError(f"path escapes the {THEME} theme: {'/'.join(parts)}")
        return path

    def _branch(self) -> str | None:
        """Proven branch name, or None: no Git, detached HEAD, a
        repo path that is not the worktree root, or any Git error
        all fail closed instead of reading as an empty branch."""
        if not (self.repo / ".git").exists():
            return None
        try:
            top = subprocess.run(
                ["git", "-C", str(self.repo), "rev-parse",
                 "--show-toplevel"],
                capture_output=True, text=True, timeout=15)
            out = subprocess.run(
                ["git", "-C", str(self.repo), "branch",
                 "--show-current"],
                capture_output=True, text=True, timeout=15)
        except (OSError, subprocess.SubprocessError):
            return None
        if top.returncode != 0 or out.returncode != 0:
            return None
        if Path(top.stdout.strip()).resolve() != self.repo:
            return None
        branch = out.stdout.strip()
        if not branch or not re.match(
                r"^[A-Za-z0-9][A-Za-z0-9._/-]*$", branch):
            return None
        return branch

    def _guard_write(self, dry_run: bool, confirm: str) -> None:
        if dry_run:
            return
        if confirm != CONFIRM:
            raise GuardError(
                f"applying needs confirm={CONFIRM!r}; dry_run is the default"
            )
        branch = self._branch()
        if branch is None:
            raise GuardError(
                "refusing to write: no named story branch is proven "
                "(detached HEAD, missing .git, or repo is not the "
                "Git worktree root all fail closed)")
        if branch in ("main", "master"):
            raise GuardError(
                f"refusing to write on branch {branch}: use a story branch, "
                "then pull request, CI, reviewer, security and QA"
            )

    def _write(self, path: Path, content: str, dry_run: bool) -> dict:
        old = path.read_text() if path.exists() else None
        result = {
            "path": str(path.relative_to(self.repo)),
            "dry_run": dry_run,
            "changed": old != content,
            "bytes": len(content.encode()),
            "next": "branch, pull request, CI, reviewer and security "
                    "verdicts at exact head, Playwright QA, test2 smoke",
        }
        if dry_run or old == content:
            return result
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content)
        check = self.validate_design({})
        if not check["ok"]:
            if old is None:
                path.unlink()
            else:
                path.write_text(old)
            raise GuardError(
                "validation failed after write, previous file restored: "
                + "; ".join(check["errors"])
            )
        result["validation"] = "pass"
        return result

    def _theme_json(self) -> dict:
        return json.loads((self.theme_dir / "theme.json").read_text())

    # -- tokens --------------------------------------------------------
    def tokens_read(self, args: dict) -> dict:
        theme = self._theme_json()
        palette = {
            c["slug"]: c["color"]
            for c in theme["settings"]["color"]["palette"]
        }
        css = (self.theme_dir / "assets" / "tokens.css").read_text()
        skins = {}
        for skin in ("light", "dark"):
            block = re.search(
                r'html\[data-theme="%s"\]\s*\{(.*?)\}' % skin, css, re.S
            )
            if skin == "light" and not block:
                block = re.search(r":root[^{]*\{(.*?)\}", css, re.S)
            skins[skin] = dict(
                re.findall(r"(--chilly-[a-z-]+)\s*:\s*([^;]+);",
                           block.group(1) if block else "")
            )
        return {"theme": THEME, "palette": palette, "skins": skins}

    def tokens_update(self, args: dict) -> dict:
        token = args.get("token", "")
        value = args.get("value", "")
        skin = args.get("skin", "light")
        dry_run = bool(args.get("dry_run", True))
        if token not in TOKENS:
            raise GuardError(f"token must be one of {TOKENS}, got {token!r}")
        if not HEX_RE.match(str(value)):
            raise GuardError(f"value must be a hex colour like #FFD02E, got {value!r}")
        if skin not in ("light", "dark"):
            raise GuardError("skin must be light or dark")
        self._guard_write(dry_run, str(args.get("confirm", "")))
        changed = []
        if skin == "light":
            theme = self._theme_json()
            hit = False
            for entry in theme["settings"]["color"]["palette"]:
                if entry["slug"] == token:
                    entry["color"] = value.upper()
                    hit = True
            if not hit:
                raise GuardError(f"token {token} not in theme.json palette")
            changed.append(self._write(
                self.theme_dir / "theme.json",
                json.dumps(theme, indent=2) + "\n", dry_run,
            ))
        css_path = self.theme_dir / "assets" / "tokens.css"
        css = css_path.read_text()
        var = f"--chilly-{token}"
        if skin == "dark":
            pattern = re.compile(
                r'(html\[data-theme="dark"\]\s*\{[^}]*?' + re.escape(var)
                + r"\s*:\s*)[^;]+;"
            )
        else:
            pattern = re.compile(
                r"(:root[^{]*\{[^}]*?" + re.escape(var) + r"\s*:\s*)[^;]+;"
            )
        new_css, count = pattern.subn(r"\g<1>" + value.upper() + ";", css, count=1)
        if count != 1:
            raise GuardError(f"{var} not found in {skin} token block")
        changed.append(self._write(css_path, new_css, dry_run))
        return {"token": token, "skin": skin, "value": value.upper(),
                "writes": changed}

    # -- templates, parts, patterns ------------------------------------
    def _list(self, folder: str, suffix: str) -> dict:
        base = self._theme_path(folder)
        names = sorted(p.stem for p in base.glob(f"*{suffix}")) if base.exists() else []
        return {"theme": THEME, folder: names}

    def _read_named(self, folder: str, suffix: str, args: dict) -> dict:
        name = str(args.get("name", ""))
        if not NAME_RE.match(name):
            raise GuardError(f"name must match {NAME_RE.pattern}, got {name!r}")
        path = self._theme_path(folder, f"{name}{suffix}")
        if not path.exists():
            raise GuardError(f"not found: {folder}/{name}{suffix}")
        return {"path": str(path.relative_to(self.repo)),
                "content": path.read_text()}

    def _update_named(self, folder: str, suffix: str, args: dict) -> dict:
        name = str(args.get("name", ""))
        content = args.get("content", "")
        dry_run = bool(args.get("dry_run", True))
        if not NAME_RE.match(name):
            raise GuardError(f"name must match {NAME_RE.pattern}, got {name!r}")
        if not isinstance(content, str) or not content.strip():
            raise GuardError("content must be a non-empty string")
        if len(content.encode()) > MAX_CONTENT:
            raise GuardError(f"content over {MAX_CONTENT} bytes refused")
        validate_block_markup(content, folder, name)
        self._guard_write(dry_run, str(args.get("confirm", "")))
        return self._write(
            self._theme_path(folder, f"{name}{suffix}"), content, dry_run
        )

    def templates_list(self, args: dict) -> dict:
        return self._list("templates", ".html")

    def templates_read(self, args: dict) -> dict:
        return self._read_named("templates", ".html", args)

    def templates_update(self, args: dict) -> dict:
        return self._update_named("templates", ".html", args)

    def parts_list(self, args: dict) -> dict:
        return self._list("parts", ".html")

    def parts_read(self, args: dict) -> dict:
        return self._read_named("parts", ".html", args)

    def parts_update(self, args: dict) -> dict:
        return self._update_named("parts", ".html", args)

    def patterns_list(self, args: dict) -> dict:
        return self._list("patterns", ".php")

    def patterns_read(self, args: dict) -> dict:
        return self._read_named("patterns", ".php", args)

    def patterns_update(self, args: dict) -> dict:
        return self._update_named("patterns", ".php", args)

    # -- global and block styles ---------------------------------------
    def styles_read(self, args: dict) -> dict:
        theme = self._theme_json()
        return {"theme": THEME, "styles": theme.get("styles", {}),
                "settings": theme.get("settings", {})}

    def styles_update(self, args: dict) -> dict:
        path = str(args.get("path", ""))
        value = args.get("value")
        dry_run = bool(args.get("dry_run", True))
        if not re.match(r"^styles(\.[a-zA-Z0-9/_-]+)+$", path):
            raise GuardError(
                "path must be under styles, for example "
                "styles.elements.button.color.background"
            )
        segments = path.split(".")[1:]
        if segments[0] not in STYLE_TOP_KEYS or "css" in segments:
            raise GuardError(
                "custom CSS and unknown style sections are refused; "
                f"styles.* starts with one of {sorted(STYLE_TOP_KEYS)}")
        errors: list[str] = []
        validate_style_value(value, errors)
        if errors:
            raise GuardError("; ".join(sorted(set(errors))))
        self._guard_write(dry_run, str(args.get("confirm", "")))
        theme = self._theme_json()
        node = theme
        keys = path.split(".")
        for key in keys[:-1]:
            node = node.setdefault(key, {})
            if not isinstance(node, dict):
                raise GuardError(f"style path crosses a non-object at {key}")
        node[keys[-1]] = value
        return self._write(
            self.theme_dir / "theme.json",
            json.dumps(theme, indent=2) + "\n", dry_run,
        )

    # -- validation ------------------------------------------------------
    def validate_design(self, args: dict) -> dict:
        errors: list[str] = []
        warnings: list[str] = []
        required = [
            "style.css", "theme.json", "functions.php",
            "templates/index.html", "templates/front-page.html",
            "templates/taxonomy-product_cat.html",
            "parts/header.html", "parts/footer.html",
            "assets/tokens.css", "assets/components.css",
        ]
        for rel in required:
            if not (self.theme_dir / rel).exists():
                errors.append(f"missing required file {rel}")
        try:
            theme = self._theme_json()
        except (ValueError, OSError) as exc:
            return {"ok": False, "errors": [f"theme.json invalid: {exc}"],
                    "warnings": warnings}
        if theme.get("version") != 3:
            errors.append("theme.json version must be 3")
        if "schemas.wp.org" not in str(theme.get("$schema", "")):
            warnings.append("theme.json $schema pointer missing")
        slugs = {c.get("slug") for c in
                 theme.get("settings", {}).get("color", {}).get("palette", [])}
        missing = [t for t in TOKENS if t not in slugs]
        if missing:
            errors.append(f"palette missing semantic tokens {missing}")
        for part in theme.get("templateParts", []):
            if not (self.theme_dir / "parts" / f"{part.get('name')}.html").exists():
                errors.append(f"templatePart {part.get('name')} has no file")
        for tpl in theme.get("customTemplates", []):
            if not (self.theme_dir / "templates" / f"{tpl.get('name')}.html").exists():
                errors.append(f"customTemplate {tpl.get('name')} has no file")
        for css in self.theme_dir.rglob("*.css"):
            if css.name == "tokens.css":
                continue
            if RAW_COLOUR_RE.search(css.read_text()):
                errors.append(
                    f"hardcoded colour outside token declarations: "
                    f"{css.relative_to(self.theme_dir)}"
                )
        for folder, suffix in (("templates", ".html"),
                               ("parts", ".html"),
                               ("patterns", ".php")):
            for item in sorted((self.theme_dir / folder).glob(f"*{suffix}")):
                try:
                    validate_block_markup(
                        item.read_text(), folder, item.stem)
                except GuardError as exc:
                    errors.append(f"{folder}/{item.name}: {exc}")
        style_errors: list[str] = []
        validate_style_value(theme.get("styles", {}), style_errors)
        errors.extend(style_errors)
        header = self.theme_dir / "parts" / "header.html"
        if header.exists():
            text = header.read_text()
            if text.count('"chilly-logo"') < 1:
                errors.append("header must carry exactly one logo")
            # Story 126 (Sohail 2026-12-23): no header menu,
            # hamburger or Get eSIM. Logo plus only Login, Cart,
            # dark/light, language and currency.
            for banned in ("wp:navigation", "navigation-link", "Get eSIM"):
                if banned in text:
                    errors.append(f"header must not carry menu or Get eSIM: {banned}")
            for kept in ("chilly-login-link", "chilly_cart_link",
                         "chilly_theme_toggle", "chilly_locale_controls"):
                if kept not in text:
                    errors.append(f"header missing kept control: {kept}")
        if not (self.repo / "DESIGN.md").exists():
            errors.append("DESIGN.md missing from repo root")
        return {"ok": not errors, "errors": errors, "warnings": warnings,
                "theme": THEME}

    # -- preview and rollback --------------------------------------------
    def preview_screenshot_trigger(self, args: dict) -> dict:
        """Honest plan only: this server queues nothing.

        It never runs gh, a workflow, or a browser. The coordinator
        runs the returned command (or the CI preview-screenshots
        artifact job) and links the resulting artifact in the pull
        request. Status says not_queued so no caller can mistake
        the plan for queued work.
        """
        url = str(args.get("url", "https://test2.blackbyte.net/"))
        parsed = urlparse(url)
        if parsed.hostname not in ALLOWED_HOSTS:
            raise GuardError(
                f"preview host refused: {parsed.hostname!r}. Test2 or "
                "localhost only, never live."
            )
        if parsed.username or parsed.password:
            raise GuardError("preview URL must not carry credentials")
        if parsed.hostname == "test2.blackbyte.net":
            if parsed.scheme != "https" or parsed.port not in (None, 443):
                raise GuardError("test2 preview URL must be https")
        elif parsed.scheme not in ("http", "https"):
            raise GuardError("localhost preview URL must be http or https")
        viewports = args.get("viewports", ["mobile", "tablet", "desktop"])
        schemes = args.get("schemes", ["light", "dark"])
        if not set(viewports) <= {"mobile", "tablet", "desktop"}:
            raise GuardError("viewports must be mobile, tablet or desktop")
        if not set(schemes) <= {"light", "dark"}:
            raise GuardError("schemes must be light or dark")
        return {
            "status": "not_queued",
            "queued": False,
            "target": url,
            "viewports": viewports,
            "schemes": schemes,
            "command": "gh workflow run qa-uiux.yml "
                       "--repo alphaminds-ai/chilly-factory-lean",
            "note": "Plan only: nothing was queued or triggered. "
                    "Screenshots come from the CI preview-screenshots "
                    "artifact or the test2 QA workflow artifact, "
                    "linked in the pull request; this server never "
                    "touches live.",
        }

    def git_rollback_plan(self, args: dict) -> dict:
        ref = str(args.get("ref", "theme-backup-2026-12-22-pre-rebuild"))
        if not re.match(r"^(theme-backup-[a-z0-9-]+|revert-pr-\d+)$", ref):
            raise GuardError(
                "ref must be a theme-backup-* tag or revert-pr-<number>"
            )
        return {
            "ref": ref,
            "target": "test2.blackbyte.net only",
            "steps": [
                f"Redeploy {ref} to test2 only, or revert the story "
                "pull request on a new branch.",
                "Merge only with green CI plus independent reviewer "
                "and security verdicts at the exact head.",
                "Run staging smoke and Playwright QA screenshots on "
                "mobile, tablet and desktop, light and dark.",
                "Live stays parked and dry-run stays on throughout.",
            ],
            "note": "Plan only. This server never deploys or rolls back "
                    "a site directly.",
        }

    def git_diff_summary(self, args: dict) -> dict:
        branch = self._branch()
        if branch is None:
            return {"branch": None,
                    "diff": "no proven branch (detached or no .git)"}
        out = subprocess.run(
            ["git", "-C", str(self.repo), "diff", "--stat"],
            capture_output=True, text=True, timeout=15,
        )
        return {"branch": branch, "diff": out.stdout.strip() or "clean"}


def tool_defs() -> list[dict]:
    def schema(props: dict, required: list[str]) -> dict:
        return {"type": "object", "properties": props,
                "required": required, "additionalProperties": False}

    write_props = {
        "dry_run": {"type": "boolean", "default": True},
        "confirm": {"type": "string",
                    "description": "APPLY_TO_WORKING_TREE to apply"},
    }
    named = {"name": {"type": "string", "pattern": NAME_RE.pattern}}
    named_write = {**named, "content": {"type": "string"}, **write_props}
    defs = [
        ("theme_tokens_read", "Read theme.json palette and light/dark semantic tokens.",
         schema({}, [])),
        ("theme_tokens_update", "Update one semantic token colour in theme.json and tokens.css. Dry-run by default.",
         schema({"token": {"type": "string", "enum": TOKENS},
                 "value": {"type": "string", "pattern": HEX_RE.pattern},
                 "skin": {"type": "string", "enum": ["light", "dark"]},
                 **write_props}, ["token", "value"])),
        ("templates_list", "List block templates.", schema({}, [])),
        ("templates_read", "Read one block template.", schema(named, ["name"])),
        ("templates_update", "Update one block template in the working tree. Dry-run by default.",
         schema(named_write, ["name", "content"])),
        ("parts_list", "List template parts.", schema({}, [])),
        ("parts_read", "Read one template part.", schema(named, ["name"])),
        ("parts_update", "Update one template part in the working tree. Dry-run by default.",
         schema(named_write, ["name", "content"])),
        ("patterns_list", "List block patterns.", schema({}, [])),
        ("patterns_read", "Read one block pattern.", schema(named, ["name"])),
        ("patterns_update", "Update one block pattern in the working tree. Dry-run by default.",
         schema(named_write, ["name", "content"])),
        ("styles_read", "Read theme.json global and block styles and settings.",
         schema({}, [])),
        ("styles_update", "Update one styles.* path in theme.json. Dry-run by default.",
         schema({"path": {"type": "string"},
                 "value": {"type": ["string", "number", "boolean", "object"]},
                 **write_props}, ["path", "value"])),
        ("validate_design", "Validate DESIGN.md rules: theme.json v3 schema, required files, semantic tokens, registered parts and templates, pattern headers, hardcoded colour ban, single header logo and action.",
         schema({}, [])),
        ("preview_screenshot_trigger", "Return an honest not-queued Playwright screenshot plan for test2 or localhost only. Queues nothing; live hosts refused.",
         schema({"url": {"type": "string"},
                 "viewports": {"type": "array", "items": {"type": "string"}},
                 "schemes": {"type": "array", "items": {"type": "string"}}}, [])),
        ("git_rollback_plan", "Return the guarded rollback plan for a backup tag or pull request revert. Plan only, never deploys.",
         schema({"ref": {"type": "string"}}, [])),
        ("git_diff_summary", "Show current branch and working-tree diff summary.",
         schema({}, [])),
    ]
    return [{"name": n, "description": d, "inputSchema": s}
            for n, d, s in defs]


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--repo", default=os.environ.get("CHILLY_REPO", "."))
    args = parser.parse_args()
    try:
        builder = SiteBuilder(Path(args.repo))
    except GuardError as exc:
        print(str(exc), file=sys.stderr)
        return 2
    handlers = {
        "theme_tokens_read": builder.tokens_read,
        "theme_tokens_update": builder.tokens_update,
        "templates_list": builder.templates_list,
        "templates_read": builder.templates_read,
        "templates_update": builder.templates_update,
        "parts_list": builder.parts_list,
        "parts_read": builder.parts_read,
        "parts_update": builder.parts_update,
        "patterns_list": builder.patterns_list,
        "patterns_read": builder.patterns_read,
        "patterns_update": builder.patterns_update,
        "styles_read": builder.styles_read,
        "styles_update": builder.styles_update,
        "validate_design": builder.validate_design,
        "preview_screenshot_trigger": builder.preview_screenshot_trigger,
        "git_rollback_plan": builder.git_rollback_plan,
        "git_diff_summary": builder.git_diff_summary,
    }
    for line in sys.stdin:
        line = line.strip()
        if not line:
            continue
        try:
            request = json.loads(line)
        except ValueError:
            continue
        method = request.get("method", "")
        req_id = request.get("id")
        if req_id is None:
            continue  # notification
        try:
            if method == "initialize":
                result = {
                    "protocolVersion": "2024-11-05",
                    "capabilities": {"tools": {}},
                    "serverInfo": {"name": "chilly-site-builder",
                                   "version": "1.0.0"},
                }
            elif method == "ping":
                result = {}
            elif method == "tools/list":
                result = {"tools": tool_defs()}
            elif method == "tools/call":
                params = request.get("params", {})
                name = params.get("name", "")
                if name not in handlers:
                    raise GuardError(f"unknown tool {name!r}")
                output = handlers[name](params.get("arguments") or {})
                result = {
                    "content": [{"type": "text",
                                 "text": json.dumps(output, indent=2)}],
                    "structuredContent": output,
                    "isError": False,
                }
            else:
                raise GuardError(f"unknown method {method!r}")
            reply = {"jsonrpc": "2.0", "id": req_id, "result": result}
        except GuardError as exc:
            reply = {
                "jsonrpc": "2.0", "id": req_id,
                "result": {
                    "content": [{"type": "text", "text": str(exc)}],
                    "isError": True,
                },
            }
        print(json.dumps(reply), flush=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
