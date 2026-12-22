# Story 111 semantic tokens tablet gate

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 111.
Story ask: does Story 111 enforce semantic tokens, hardcoded colour ban, tablet QA at the exact head?
- ASK: each gate names its question, who is asked, Story 111, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-071 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
