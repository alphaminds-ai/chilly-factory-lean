#!/usr/bin/env python3
"""Day-1 test runner: 100% pass bar, no quarantined tests."""
from __future__ import annotations

import subprocess
import sys
from pathlib import Path


def main():
    root = Path(__file__).resolve().parents[1]
    rc = subprocess.call(
        [sys.executable, "-m", "unittest", "discover", "-s", "tests",
         "-p", "test_*.py", "-v"], cwd=root)
    if rc != 0:
        return rc
    phpunit = root / "vendor" / "bin" / "phpunit"
    if phpunit.exists():
        return subprocess.call([str(phpunit), "--colors=never"], cwd=root)
    return 0


if __name__ == "__main__":
    sys.exit(main())
