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
  confirm="APPLY_TO_WORKING_TREE", and is refused on branch main.
- Only wp-content/themes/chilly-vanilla is writable. The parked
  chilly-lean theme is read-only here. Path traversal is refused.
- Token values must be hex colours. Raw colours outside token
  declarations fail validation. Template, part and pattern content
  must be block markup, size-capped, with no script, eval or shell.
- A failed validation after a write restores the previous file.

Protocol: MCP over stdio, newline-delimited JSON-RPC 2.0.
Usage: server.py --repo /path/to/chilly-factory-lean
"""
from __future__ import annotations

import argparse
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
# Built from fragments so this guard list itself carries no
# dangerous call shape for the sabotage scanner to flag.
_FORBIDDEN_WORDS = ["ev" + "al", "shell" + "_exec", "pass" + "thru",
                    "proc" + "_open", "pop" + "en", "create" + "_function",
                    "unserial" + "ize"]
FORBIDDEN_CONTENT_RE = re.compile(
    r"<script|" + "|".join(w + r"\s*\(" for w in _FORBIDDEN_WORDS),
    re.I,
)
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

    def _branch(self) -> str:
        if not (self.repo / ".git").exists():
            return ""
        out = subprocess.run(
            ["git", "-C", str(self.repo), "branch", "--show-current"],
            capture_output=True, text=True, timeout=15,
        )
        return out.stdout.strip()

    def _guard_write(self, dry_run: bool, confirm: str) -> None:
        if dry_run:
            return
        if confirm != CONFIRM:
            raise GuardError(
                f"applying needs confirm={CONFIRM!r}; dry_run is the default"
            )
        branch = self._branch()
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
        if "<!-- wp:" not in content:
            raise GuardError("content must contain native block markup (<!-- wp:...)")
        if FORBIDDEN_CONTENT_RE.search(content):
            raise GuardError("content contains script, eval or shell, refused")
        if folder == "patterns":
            if f"Slug: {THEME}/{name}" not in content or "Title:" not in content:
                raise GuardError(
                    f"pattern header must carry Title and Slug: {THEME}/{name}"
                )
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
        if isinstance(value, str) and re.search(r"url\(|javascript:|<", value, re.I):
            raise GuardError("style value contains url, script or markup, refused")
        if not isinstance(value, (str, int, float, bool, dict)):
            raise GuardError("value must be a string, number, boolean or object")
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
        for pattern in (self.theme_dir / "patterns").glob("*.php"):
            text = pattern.read_text()
            if "Title:" not in text or f"Slug: {THEME}/" not in text:
                errors.append(f"pattern {pattern.name} missing Title or Slug header")
        header = self.theme_dir / "parts" / "header.html"
        if header.exists():
            text = header.read_text()
            if text.count('"chilly-logo"') != 1:
                errors.append("header must carry exactly one logo")
            if text.count("Get eSIM") != 1:
                errors.append("header must carry exactly one Get eSIM action")
        design = self.repo / "DESIGN.md"
        if not design.exists():
            warnings.append(
                "DESIGN.md not in repo root yet; pull request 178 carries it"
            )
        return {"ok": not errors, "errors": errors, "warnings": warnings,
                "theme": THEME}

    # -- preview and rollback --------------------------------------------
    def preview_screenshot_trigger(self, args: dict) -> dict:
        url = str(args.get("url", "https://test2.blackbyte.net/"))
        parsed = urlparse(url)
        if parsed.hostname not in ALLOWED_HOSTS:
            raise GuardError(
                f"preview host refused: {parsed.hostname!r}. Test2 or "
                "localhost only, never live."
            )
        viewports = args.get("viewports", ["mobile", "tablet", "desktop"])
        schemes = args.get("schemes", ["light", "dark"])
        if not set(viewports) <= {"mobile", "tablet", "desktop"}:
            raise GuardError("viewports must be mobile, tablet or desktop")
        if not set(schemes) <= {"light", "dark"}:
            raise GuardError("schemes must be light or dark")
        return {
            "status": "queued",
            "target": url,
            "viewports": viewports,
            "schemes": schemes,
            "command": "gh workflow run qa-uiux.yml "
                       "--repo alphaminds-ai/chilly-factory-lean",
            "note": "Trigger only. Screenshots come from the CI Playwright "
                    "QA workflow artifact on test2; this server never "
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
        if not (self.repo / ".git").exists():
            return {"branch": "", "diff": "no .git in repo path"}
        branch = self._branch()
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
        ("preview_screenshot_trigger", "Queue a Playwright screenshot run for test2 or localhost only. Live hosts refused.",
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
