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
        self.assertEqual(out["status"], "queued")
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


if __name__ == "__main__":
    unittest.main()
