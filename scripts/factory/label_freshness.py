#!/usr/bin/env python3
"""Bind the policy-approved label to the exact PR head.

The label is stale across pushes: a label applied for one
head must not waive forbidden-path/money-path/unscanned
classes on a later head. This check passes only when the
latest policy-approved labeling event is at or after the
head commit time, so the label was (re-)applied for this
exact head. It runs in CI before any install, alongside the
sabotage suite, and fails closed on any API error.

Residual: a pull request that edits the workflow runs its
own edited checks (self-modifying CI). Closing that needs
branch protection / CODEOWNERS on workflow and factory
paths, which is a repository-settings decision for Sohail;
verified 2026-12-26 via gh: main is not branch-protected
and no CODEOWNERS file exists. This script does not claim
otherwise.
"""
import json
import os
import sys
import urllib.request
from datetime import datetime, timezone


def _parse(ts):
    return datetime.fromisoformat(ts.replace("Z", "+00:00"))


def label_is_fresh(events, head_commit_time):
    """True only if policy-approved was applied at/after the
    head commit time (label earned on this exact head)."""
    labeled = [e for e in events
               if e.get("event") == "labeled"
               and (e.get("label") or {}).get("name")
               == "policy-approved"]
    if not labeled:
        return False
    latest = max(_parse(e["created_at"]) for e in labeled)
    return latest >= _parse(head_commit_time)


def _api(path, token):
    req = urllib.request.Request(
        "https://api.github.com" + path,
        headers={"Authorization": "Bearer " + token,
                 "Accept": "application/vnd.github+json"})
    with urllib.request.urlopen(req, timeout=30) as resp:
        return json.load(resp)


def main():
    token = os.environ.get("GITHUB_TOKEN", "")
    repo = os.environ.get("GITHUB_REPOSITORY", "")
    pr = os.environ.get("PR_NUMBER", "")
    head = os.environ.get("HEAD_SHA", "")
    if not (token and repo and pr and head):
        print("label-freshness: missing env, failing closed")
        return 1
    try:
        commit = _api(f"/repos/{repo}/commits/{head}", token)
        head_time = commit["commit"]["committer"]["date"]
        events = []
        page = 1
        while True:
            batch = _api(
                f"/repos/{repo}/issues/{pr}/events"
                f"?per_page=100&page={page}", token)
            events.extend(batch)
            if len(batch) < 100:
                break
            page += 1
    except Exception as exc:  # fail closed, never waive on error
        print(f"label-freshness: API error {exc}, failing closed")
        return 1
    if label_is_fresh(events, head_time):
        print("label-freshness: policy-approved label is fresh "
              "for exact head")
        return 0
    print("label-freshness: policy-approved label predates the "
          "head commit; remove and re-apply it after reviewer "
          "and security PASS on this exact head")
    return 1


if __name__ == "__main__":
    sys.exit(main())
