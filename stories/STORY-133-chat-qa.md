# Story 133 — Chatbot QA route repair

- ASK: Ask/Help hidden over home cards <=1024 by design; QA clicked
  chat on home and timed out. QA must open chatbot on support page
  at those widths, proving it still works where visible.
- CHECK: full QA no view-exception, chatbot clauses pass.
- DECIDE: green CI reviewer security deploy QA.
- SAVE: DEF-084 until phone check.
- PICK: CI guardrail US-09.
Test2 dry-run native only.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 133.
Story ask: does Story 133 route chatbot QA correctly on test2, at exact head?
- ASK: each gate names question, who, Story 133, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
