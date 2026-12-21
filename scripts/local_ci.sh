#!/usr/bin/env bash
set -euo pipefail
python3 scripts/factory/policy_gate.py
# Story 23 clean-code gates: completeness for story 23+ contracts,
# first-pass reported every run (unknown never counted).
python3 scripts/factory/contract_completeness.py --stories-dir stories
if [ -e design/screenshot-manifest.json ]; then
  python3 scripts/factory/screenshot_gate.py design/screenshot-manifest.json
fi
python3 scripts/factory/first_pass.py metrics.csv --stories-dir stories --min-rate 0.35
python3 tests/run.py
for s in stories/STORY-*.md; do echo "contract: $s"; done
if command -v php >/dev/null && [ -d vendor ]; then composer run phpstan; fi
echo "local_ci PASS"
