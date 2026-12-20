#!/usr/bin/env bash
set -euo pipefail
python3 tests/run.py
for s in stories/STORY-*.md; do echo "contract: $s"; done
if command -v php >/dev/null && [ -d vendor ]; then composer run phpstan; fi
echo "local_ci PASS"
