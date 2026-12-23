#!/usr/bin/env bash
set -euo pipefail
python3 scripts/factory/policy_gate.py
python3 scripts/factory/gates.py
python3 scripts/factory/acdsp_visual_gate.py
python3 -m unittest tests.test_story140_money_secrecy_gate -v
python3 tests/run.py
for s in stories/STORY-*.md; do echo "contract: $s"; done
if command -v php >/dev/null && [ -d vendor ]; then composer run phpstan; fi
echo "local_ci PASS"
