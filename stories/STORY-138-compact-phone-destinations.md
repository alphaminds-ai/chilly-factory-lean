# Story 138 — Compact phone destination rows (DEF-086)

- ASK: Sohail 2026-12-23 12:42 Asia/Dubai still sees horizontal
  country names taking the whole phone screen and no visible UI
  change. Reproduced fresh on test2 at 390px: one-column cards
  358x84px, name block 263px, giant pill rows. Deployed
  components.css hash matched main Story 137, so this is the
  shipped design, not stale deploy. HTML is no-store; CSS is
  versioned by file time and cached 7 days.
- CHECK: phone destination rows stay one after another in one
  column but compact: card height 56-72px, name font at most
  17px, radius at most 18px, name width at least 180px, no
  mid-word break, meta readable, touch target at least 56px.
  Desktop three destination columns preserved, card width under
  600px. Header controls preserved. Ask Chilly and bottom bar
  never cover destination names or prices. Bottom-bar links
  share one baseline.
- DECIDE: green CI plus independent reviewer and security PASS
  on exact head, then merge and deploy test2 only under Sohail
  green auto-approve rule. Red work repairs, never Done.
- SAVE: DEF-086, PR, CI, deploy, QA run ids, phone light/dark
  and desktop screenshots, cache headers, asset hashes.
- PICK: CI guardrail US-09 after Sohail phone check.
Test2 only, live parked, dry-run ON, Version 1 paused.
Native WordPress theme CSS only. No product facts hardcoded.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 138.
Story ask: does Story 138 make phone destination rows compact
and readable on test2, at exact head, without breaking desktop?
- ASK: each gate names question, who, Story 138, head.
- CHECK: CI, reviewer, security, Playwright evidence exact head.
- DECIDE: PASS, FAIL-repair, PARK or DISCARD by policy/gates.json.
- SAVE: verdicts, run ids, screenshots, no secrets.
- PICK: merge and deploy, repair, next, park or discard, owner.
