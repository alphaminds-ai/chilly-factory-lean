# Story 111: semantic tokens and tablet visual gate (DEF-071 follow-up)

Ask: WordPress semantic CSS tokens, no Tailwind, hardcoded component hex banned, tablet-light/dark QA views, footer duplicate and Ask/Help overlap assertions. Check: local CI, gate bad fixture, Playwright QA post-merge. Decide: green exact head only, rollback on post-merge QA fail. Save: this contract and DEF-071. Pick: next after Save.

# Story 110 — India plan cards and visual gate (DEF-071, issue #170)
Risk: high (policy gate script and CI wiring, theme plan
cards, plugin debug marker; no auth, money or dry-run change).
Policy deviation: policy/defects.json gains DEF-071 and CI
gains a gate step, so the policy-approved label is required.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only.
Sohail India dark screenshots, 2026-12-22: Unlimited toggle
confusion, plan cards nested in one giant yellow border,
price detached before the next plan, Plan details detached,
duplicate Cart in header, footer uneven, Hello Factory V2
debug text visible, Ask and Help overlap, dark flat.
Server truth checked: India All 28, Unlimited 12, Fixed 16,
rows carry matching data-plan-type. The visual hierarchy made
visible plans hard to read.
Ask Check Decide Save Pick machine enforcement:
- ASK: contract names exact visual and functional result.
- CHECK: unit, PHPStan, security, Playwright screenshots and
  clicks mobile and desktop, light and dark, screenshot
  artifact required; unknown never PASS.
- DECIDE: green only on exact head with reviewer, security
  and visual pass; else repair, dead-letter, discard and
  rewrite; post-merge failure triggers rollback story.
- SAVE: defect, policy, test and status saved before Done.
- PICK: next ready story only after Save; idle watchdog
  starts work or raises a defect.
policy/visual-gate.json records this and
scripts/factory/acdsp_visual_gate.py enforces it in local CI
and GitHub CI. A deliberate failing fixture in the unit test
proves the gate blocks bad visual evidence.
- requires-1: each plan is one card grid radio, name and
  details, price attached at the same top baseline; selected
  card is clear without a giant nested border; details stay
  inside their own card.
- requires-2: Hello Factory V2 debug text is hidden from
  customers (marker data stays for smoke), duplicate Woo
  mini-cart is hidden so one Cart remains, footer columns
  align evenly on mobile.
- ensures-1: QA plan-cards-110 clicks All, Unlimited and
  Fixed on a destination and requires visible counts equal
  the toggle counts, price inside its card, details inside
  its card, no debug text, one Cart link, overflow and theme,
  mobile and desktop, light and dark, with screenshots.
- ensures-2: the visual gate script fails on a deliberate
  bad fixture and passes on the real repository evidence.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, plan facts and prices unchanged.
- failure-1: wrong visible count, detached price, debug text
  or duplicate Cart fails QA closed; rollback is reverting.
- forbidden-1: green count alone as Done, weakening QA.
| requires-1 | test:tests/test_story110_india_visual.py::test_plan_card_grid |
| requires-2 | test:tests/test_story110_india_visual.py::test_debug_and_duplicates_gone |
| ensures-1 | test:tests/test_story110_india_visual.py::test_qa_clause |
| ensures-2 | test:tests/test_story110_india_visual.py::test_visual_gate_blocks_bad_fixture |
| invariants-1 | test:tests/test_story110_india_visual.py::test_plan_card_grid |
| failure-1 | test:tests/test_story110_india_visual.py::test_qa_clause |
| forbidden-1 | test:tests/test_story110_india_visual.py::test_visual_gate_blocks_bad_fixture |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 110.
Story ask: does Story 110 fix India plan cards and machine
enforce the visual gate on test2, at exact head?
- ASK: each gate names its question, who is asked, Story 110, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids and DEF-071 with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.

## Gemini review (harsh)
Share pages returned only a sign-in shell to fetched text on
2026-12-22, so their full content is unknown and not claimed.
Third share 1a9hRyqHVdcm also returned only a sign-in shell; content unknown. The Tailwind token text Sohail pasted: agree semantic tokens
(canvas, surface, border, text, accent, radius, shadow, font)
stop hardcoded drift. Disagree adding Tailwind or React to a
WordPress theme. Adopted: WordPress CSS semantic tokens, a
machine ban on component hex colours outside token lines, and
tablet views. Unproven: any other Gemini claim.
