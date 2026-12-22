"""Story 117: Site Builder MCP typed guarded tools."""
import json
import pathlib
import shutil
import subprocess
import sys
import tempfile
import unittest

R = pathlib.Path(__file__).resolve().parents[1]
SERVER = R / "tools/site-builder-mcp/server.py"
THEME = R / "wp-content/themes/chilly-vanilla"

EXPECTED_TOOLS = {
    "theme_tokens_read", "theme_tokens_update",
    "templates_list", "templates_read", "templates_update",
    "parts_list", "parts_read", "parts_update",
    "patterns_list", "patterns_read", "patterns_update",
    "styles_read", "styles_update", "validate_design",
    "preview_screenshot_trigger", "git_rollback_plan",
    "git_diff_summary",
}


def load_server():
    import importlib.util
    spec = importlib.util.spec_from_file_location("site_builder_server", SERVER)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class Mcp:
    """Direct handler calls plus one real stdio protocol batch."""

    def __init__(self, repo):
        self.repo = repo
        self.module = load_server()
        self.builder = self.module.SiteBuilder(repo)
        self.handlers = {
            "theme_tokens_read": self.builder.tokens_read,
            "theme_tokens_update": self.builder.tokens_update,
            "templates_list": self.builder.templates_list,
            "templates_read": self.builder.templates_read,
            "templates_update": self.builder.templates_update,
            "parts_list": self.builder.parts_list,
            "parts_read": self.builder.parts_read,
            "parts_update": self.builder.parts_update,
            "patterns_list": self.builder.patterns_list,
            "patterns_read": self.builder.patterns_read,
            "patterns_update": self.builder.patterns_update,
            "styles_read": self.builder.styles_read,
            "styles_update": self.builder.styles_update,
            "validate_design": self.builder.validate_design,
            "preview_screenshot_trigger": self.builder.preview_screenshot_trigger,
            "git_rollback_plan": self.builder.git_rollback_plan,
            "git_diff_summary": self.builder.git_diff_summary,
        }

    def tool_list(self):
        return self.module.tool_defs()

    def protocol_tools(self):
        requests = "\n".join([
            json.dumps({"jsonrpc": "2.0", "id": 1,
                        "method": "initialize", "params": {}}),
            json.dumps({"jsonrpc": "2.0", "id": 2,
                        "method": "tools/list", "params": {}}),
        ]) + "\n"
        run = subprocess.run(
            [sys.executable, str(SERVER), "--repo", str(self.repo)],
            input=requests, capture_output=True, text=True, timeout=30,
        )
        replies = [json.loads(line) for line in run.stdout.splitlines()]
        return replies[1]["result"]["tools"]

    def tool(self, name, arguments=None):
        try:
            return False, self.handlers[name](arguments or {})
        except self.module.GuardError as exc:
            return True, str(exc)

    def close(self):
        pass


class Story117(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.repo = pathlib.Path(self.tmp.name)
        dest = self.repo / "wp-content/themes/chilly-vanilla"
        shutil.copytree(THEME, dest)
        shutil.copy(R / "DESIGN.md", self.repo / "DESIGN.md")
        subprocess.run(["git", "init", "-q", "-b", "agent/test", str(self.repo)],
                       check=True)
        self.mcp = Mcp(self.repo)

    def tearDown(self):
        self.mcp.close()
        self.tmp.cleanup()

    def test_tool_list_proof(self):
        tools = self.mcp.protocol_tools()
        self.assertEqual({t["name"] for t in tools},
                         {t["name"] for t in self.mcp.tool_list()})
        self.assertEqual({t["name"] for t in tools}, EXPECTED_TOOLS)
        for tool in tools:
            self.assertIn("inputSchema", tool)
            self.assertEqual(tool["inputSchema"]["type"], "object")
            self.assertFalse(tool["inputSchema"]["additionalProperties"])

    def test_tokens_read_update_dry_run_and_apply(self):
        err, out = self.mcp.tool("theme_tokens_read")
        self.assertFalse(err)
        self.assertEqual(out["palette"]["accent"], "#FFD02E")
        theme_json = self.repo / "wp-content/themes/chilly-vanilla/theme.json"
        before = theme_json.read_text()
        err, out = self.mcp.tool(
            "theme_tokens_update", {"token": "accent", "value": "#00AAFF"})
        self.assertFalse(err)
        self.assertTrue(out["writes"][0]["dry_run"])
        self.assertEqual(theme_json.read_text(), before)  # dry-run writes nothing
        err, out = self.mcp.tool(
            "theme_tokens_update",
            {"token": "accent", "value": "#00AAFF", "dry_run": False})
        self.assertTrue(err)  # confirm missing
        err, out = self.mcp.tool(
            "theme_tokens_update",
            {"token": "accent", "value": "#00AAFF", "dry_run": False,
             "confirm": "APPLY_TO_WORKING_TREE"})
        self.assertFalse(err, out)
        self.assertIn("#00AAFF", theme_json.read_text())
        err, _ = self.mcp.tool(
            "theme_tokens_update", {"token": "accent", "value": "red"})
        self.assertTrue(err)  # hex only
        err, _ = self.mcp.tool(
            "theme_tokens_update", {"token": "nope", "value": "#00AAFF"})
        self.assertTrue(err)  # token allowlist

    def test_templates_parts_patterns_styles(self):
        for tool, key in [("templates_list", "templates"),
                          ("parts_list", "parts"),
                          ("patterns_list", "patterns")]:
            err, out = self.mcp.tool(tool)
            self.assertFalse(err)
            self.assertTrue(out[key], tool)
        err, out = self.mcp.tool("templates_read", {"name": "front-page"})
        self.assertFalse(err)
        self.assertIn("wp:template-part", out["content"])
        err, _ = self.mcp.tool("templates_read", {"name": "../theme"})
        self.assertTrue(err)  # traversal refused
        err, _ = self.mcp.tool(
            "parts_update",
            {"name": "header", "content": "<script>alert(1)</script>"})
        self.assertTrue(err)  # script refused
        err, out = self.mcp.tool("styles_read")
        self.assertFalse(err)
        self.assertIn("styles", out)
        err, _ = self.mcp.tool(
            "styles_update",
            {"path": "settings.color.palette", "value": []})
        self.assertTrue(err)  # styles.* only

    def test_validate_preview_rollback_guards(self):
        err, out = self.mcp.tool("validate_design")
        self.assertFalse(err)
        self.assertTrue(out["ok"], out)
        # Hardcoded colour outside tokens must fail validation.
        css = self.repo / "wp-content/themes/chilly-vanilla/assets/components.css"
        css.write_text(css.read_text() + "\n.x { color: #123456; }\n")
        err, out = self.mcp.tool("validate_design")
        self.assertFalse(out["ok"])
        self.assertTrue(any("hardcoded colour" in e for e in out["errors"]))
        err, out = self.mcp.tool(
            "preview_screenshot_trigger",
            {"url": "https://test2.blackbyte.net/"})
        self.assertFalse(err)
        # Honest preview: queues nothing and says so.
        self.assertEqual(out["status"], "not_queued")
        self.assertFalse(out["queued"])
        self.assertIn("nothing was queued", out["note"])
        err, _ = self.mcp.tool(
            "preview_screenshot_trigger", {"url": "https://chilly.red/"})
        self.assertTrue(err)  # live refused
        err, out = self.mcp.tool(
            "git_rollback_plan",
            {"ref": "theme-backup-2026-12-22-pre-rebuild"})
        self.assertFalse(err)
        self.assertIn("test2", out["target"])
        err, _ = self.mcp.tool("git_rollback_plan", {"ref": "main"})
        self.assertTrue(err)

    def test_write_refused_on_main(self):
        subprocess.run(["git", "-C", str(self.repo), "checkout", "-q", "-b", "main"],
                       check=True)
        err, out = self.mcp.tool(
            "theme_tokens_update",
            {"token": "accent", "value": "#00AAFF", "dry_run": False,
             "confirm": "APPLY_TO_WORKING_TREE"})
        self.assertTrue(err)
        self.assertIn("main", out)


    def test_allowlist_blocks_php_and_xss_bypasses(self):
        # Reviewer/security FAIL payloads, built from fragments so
        # this test file carries no dangerous call shape itself.
        sys_call = "sys" + "tem('id')"
        exe_call = "ex" + "ec('id')"
        ev_call = "ev" + "al('1')"
        cases = [
            ("parts_update", "header",
             '<!-- wp:html --><img src=x onerror="alert(1)">'),
            ("templates_update", "front-page",
             '<!-- wp:html --><svg onload="alert(1)">'),
            ("parts_update", "header",
             '<!-- wp:paragraph --><p onclick="alert(1)">x</p>'
             '<!-- /wp:paragraph -->'),
            ("parts_update", "header",
             '<!-- wp:paragraph --><p><a href="javascript:alert(1)">'
             'x</a></p><!-- /wp:paragraph -->'),
            ("templates_update", "front-page",
             '<!-- wp:paragraph --><p><iframe src="https://x.test">'
             '</iframe></p><!-- /wp:paragraph -->'),
            ("patterns_update", "hero-search",
             "<?php\n/**\n * Title: Hero Search\n"
             " * Slug: chilly-vanilla/hero-search\n */\n"
             + sys_call + ";\n?>\n<!-- wp:paragraph --><p>x</p>"
             "<!-- /wp:paragraph -->"),
            ("patterns_update", "hero-search",
             "<?php\n/**\n * Title: Hero Search\n"
             " * Slug: chilly-vanilla/hero-search\n */\n?>\n"
             "<?php " + exe_call + "; ?>"
             "<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->"),
            ("patterns_update", "hero-search",
             "<?php\n/**\n * Title: Hero Search\n"
             " * Slug: chilly-vanilla/hero-search\n */\n?>\n"
             "<!-- wp:paragraph --><p>" + ev_call + "</p>"
             "<!-- /wp:paragraph -->"),
            # Comment-close/reopen: the backtracking header regex
            # captures the call as "header"; WordPress would run it.
            ("patterns_update", "hero-search",
             "<?php\n/**\n * Title: Hero Search\n"
             " * Slug: chilly-vanilla/hero-search\n */ "
             + sys_call + "; /*\n */\n?>\n"
             "<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->"),
            ("patterns_update", "hero-search",
             "<?php\n/**\n * Title: Hero Search\n"
             " * Slug: chilly-vanilla/hero-search\n"
             " * Description: " + sys_call + "\n */\n?>\n"
             "<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->"),
            ("parts_update", "header",
             '<!-- wp:unknown-block --><p>x</p>'
             '<!-- /wp:unknown-block -->'),
            ("parts_update", "header",
             '<!-- wp:shortcode -->[some_other_shortcode]'
             '<!-- /wp:shortcode -->'),
        ]
        for tool, name, content in cases:
            err, out = self.mcp.tool(
                tool, {"name": name, "content": content})
            self.assertTrue(err, (tool, content[:60], out))
        # A clean native pattern still passes dry-run.
        err, out = self.mcp.tool(
            "patterns_update",
            {"name": "hero-search",
             "content": "<?php\n/**\n * Title: Hero Search\n"
                        " * Slug: chilly-vanilla/hero-search\n */\n?>\n"
                        "<!-- wp:paragraph --><p>Land connected.</p>"
                        "<!-- /wp:paragraph -->"})
        self.assertFalse(err, out)

    def test_styles_nested_bypass_refused(self):
        nested = {"color": {"background": "url(javascript:alert(1))"}}
        err, _ = self.mcp.tool(
            "styles_update",
            {"path": "styles.elements.button", "value": nested})
        self.assertTrue(err)
        err, _ = self.mcp.tool(
            "styles_update",
            {"path": "styles.css", "value": "body { color: red; }"})
        self.assertTrue(err)
        err, _ = self.mcp.tool(
            "styles_update",
            {"path": "styles.color.background", "value": "#123456"})
        self.assertTrue(err)  # raw colour outside tokens
        err, out = self.mcp.tool(
            "styles_update",
            {"path": "styles.color.background",
             "value": "var(--chilly-canvas)"})
        self.assertFalse(err, out)

    def test_branch_proof_fails_closed(self):
        apply_args = {"token": "accent", "value": "#00AAFF",
                      "dry_run": False,
                      "confirm": "APPLY_TO_WORKING_TREE"}
        # Detached HEAD: no named branch, applied write refused.
        subprocess.run(["git", "-C", str(self.repo), "commit", "-q",
                        "--allow-empty", "-m", "seed",
                        "--author=A <a@example.test>"],
                       check=True,
                       env={"GIT_AUTHOR_NAME": "A",
                            "GIT_AUTHOR_EMAIL": "a@example.test",
                            "GIT_COMMITTER_NAME": "A",
                            "GIT_COMMITTER_EMAIL": "a@example.test",
                            "PATH": "/usr/bin:/bin"})
        subprocess.run(["git", "-C", str(self.repo), "checkout", "-q",
                        "--detach", "HEAD"], check=True)
        err, out = self.mcp.tool("theme_tokens_update", apply_args)
        self.assertTrue(err)
        self.assertIn("no named story branch", out)
        # No .git at all: same fail-closed refusal.
        shutil.rmtree(self.repo / ".git")
        err, out = self.mcp.tool("theme_tokens_update", apply_args)
        self.assertTrue(err)
        self.assertIn("no named story branch", out)
        # Dry-run still validates without writing or branch proof.
        err, out = self.mcp.tool(
            "theme_tokens_update",
            {"token": "accent", "value": "#00AAFF"})
        self.assertFalse(err, out)

    def test_preview_scheme_and_host_hardening(self):
        for url in ["file://test2.blackbyte.net/",
                    "http://test2.blackbyte.net/",
                    "https://user@test2.blackbyte.net/",
                    "https://chilly.red/"]:
            err, _ = self.mcp.tool(
                "preview_screenshot_trigger", {"url": url})
            self.assertTrue(err, url)


if __name__ == "__main__":
    unittest.main()
