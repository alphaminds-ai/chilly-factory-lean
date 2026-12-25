#!/usr/bin/env bash
set -euo pipefail
python3 scripts/factory/policy_gate.py
python3 scripts/factory/gates.py
python3 scripts/factory/acdsp_visual_gate.py
# Gate dependencies: reinstall from the lockfile unconditionally.
# Content integrity comes from npm ci verifying the lockfile
# hashes; a version string in a stale node_modules is never trusted.
npm ci --ignore-scripts --omit=dev
node scripts/factory/parser_gate.mjs
python3 tests/run.py
for s in stories/STORY-*.md; do echo "contract: $s"; done
if command -v php >/dev/null && [ -d vendor ]; then composer run phpstan; fi
echo "local_ci PASS"
