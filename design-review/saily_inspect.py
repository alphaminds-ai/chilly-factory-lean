#!/usr/bin/env python3
"""Playwright MCP visual inspection of public saily.com pages. No login/purchase."""
import json, os, sys
sys.path.insert(0, os.path.expanduser("~/workspace/custom-connectors/custom.playwright-mcp/bin"))
from client import run_mcp, call

OUT = os.path.expanduser("~/workspace/chilly-factory-lean/design-review")
SHOTS = os.path.join(OUT, "screenshots")
os.makedirs(SHOTS, exist_ok=True)

def session(name, width, height, dark, urls, headed=True):
    reqs = [call(2, "browser_resize", {"width": width, "height": height})]
    rid = 3
    if dark:
        reqs.append(call(rid, "browser_emulate_media", {"colorScheme": "dark"})); rid += 1
    for i, url in enumerate(urls):
        reqs.append(call(rid, "browser_navigate", {"url": url})); rid += 1
        reqs.append(call(rid, "browser_wait_for", {"time": 12})); rid += 1
        reqs.append(call(rid, "browser_snapshot")); rid += 1
        slug = url.rstrip("/").split("/")[-1] or "home"
        if slug == "saily.com": slug = "home"
        reqs.append(call(rid, "browser_take_screenshot",
                         {"filename": os.path.join(SHOTS, f"saily-{slug}-{name}.png")})); rid += 1
        # scroll states via PageDown keys
        for j in range(3):
            reqs.append(call(rid, "browser_press_key", {"key": "PageDown"})); rid += 1
            reqs.append(call(rid, "browser_wait_for", {"time": 1})); rid += 1
            reqs.append(call(rid, "browser_take_screenshot",
                             {"filename": os.path.join(SHOTS, f"saily-{slug}-{name}-scroll{j+1}.png")})); rid += 1
    reqs.append(call(rid, "browser_console_messages", {"level": "error"})); rid += 1
    reqs.append(call(rid, "browser_close"))
    res = run_mcp(reqs, headed=headed, output_dir=SHOTS)
    summary = {}
    for k, r in sorted((res or {}).items()):
        texts = [c.get("text", "") for c in (r.get("result") or {}).get("content") or [] if c.get("type") == "text"]
        summary[str(k)] = {"isError": (r.get("result") or {}).get("isError"), "text": "\n".join(texts)}
    path = f"/tmp/saily-qa/{name}.json"
    json.dump(summary, open(path, "w"), indent=1)
    titles = []
    for v in summary.values():
        for line in v["text"].splitlines():
            if "Page Title" in line or "HTTP status" in line:
                titles.append(line.strip())
    print(name, "->", path)
    for t in dict.fromkeys(titles): print(" ", t)

if __name__ == "__main__":
    os.makedirs("/tmp/saily-qa", exist_ok=True)
    session("desktop-light", 1440, 1000, False, ["https://saily.com/"])
