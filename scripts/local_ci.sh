#!/usr/bin/env bash
set -euo pipefail
python3 scripts/factory/policy_gate.py
python3 scripts/factory/gates.py
python3 scripts/factory/acdsp_visual_gate.py
if [ ! -d node_modules ]; then npm ci --ignore-scripts --omit=dev; fi
node scripts/factory/parser_gate.mjs
python3 tests/run.py
for s in stories/STORY-*.md; do echo "contract: $s"; done
if command -v php >/dev/null && [ -d vendor ]; then composer run phpstan; fi
echo "local_ci PASS"
