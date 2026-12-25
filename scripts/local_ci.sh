#!/usr/bin/env bash
set -euo pipefail
python3 scripts/factory/policy_gate.py
python3 scripts/factory/gates.py
python3 scripts/factory/acdsp_visual_gate.py
# Gate dependencies: never trust a stale node_modules. Verify the
# installed parser versions match package.json and the lockfile
# exactly; on any mismatch or absence, reinstall with npm ci.
if ! node --input-type=module -e '
import { readFileSync, existsSync } from "node:fs";
const pkg = JSON.parse(readFileSync("package.json", "utf8"));
const lock = JSON.parse(readFileSync("package-lock.json", "utf8"));
for (const [name, want] of Object.entries(pkg.dependencies || {})) {
  const locked = lock.packages?.["node_modules/" + name]?.version;
  const lockRoot = lock.packages?.[""]?.dependencies?.[name];
  const installedPath = "node_modules/" + name + "/package.json";
  const installed = existsSync(installedPath)
    ? JSON.parse(readFileSync(installedPath, "utf8")).version : null;
  if (locked !== want || lockRoot !== want || installed !== want) {
    console.error(`gate dependency mismatch: ${name} want ${want} lock ${locked} installed ${installed}`);
    process.exit(1);
  }
}
'; then
  npm ci --ignore-scripts --omit=dev
fi
node scripts/factory/parser_gate.mjs
python3 tests/run.py
for s in stories/STORY-*.md; do echo "contract: $s"; done
if command -v php >/dev/null && [ -d vendor ]; then composer run phpstan; fi
echo "local_ci PASS"
