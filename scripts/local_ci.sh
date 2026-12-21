#!/usr/bin/env bash
set -euo pipefail
python3 scripts/factory/policy_gate.py
# Story 23 clean-code gates: completeness for story 23+ contracts,
# first-pass reported every run (unknown never counted).
for s in stories/STORY-2[3-9]*.md stories/STORY-[3-9][0-9]*.md; do
  if [ -e "$s" ]; then python3 scripts/factory/contract_completeness.py "$s"; fi
done
python3 scripts/factory/first_pass.py metrics.csv
python3 tests/run.py
for s in stories/STORY-*.md; do echo "contract: $s"; done
if command -v php >/dev/null && [ -d vendor ]; then composer run phpstan; fi
echo "local_ci PASS"
