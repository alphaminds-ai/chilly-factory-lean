# Story 103 — Smoke tab repair (DEF-064)
Risk: standard (staging smoke script, visual gate, visual
baseline, story contract, tests and defect register only; no
theme, plugin, endpoint, consent, secret, money or auth
change, dry-run unchanged). Policy deviation:
policy/defects.json gains DEF-064 and design/visual-baseline
.json moves to version 2, so the policy-approved label is
required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy.
Defect: staging deploy run 51042804644 deployed Story 102 to
test2, mirror smoke passed popular 8 unique with Show all,
plan grid 0 and footer last, then smoke failed on
desktop-light with "active tab bg" empty. Story 101
declutter removed the home tabs, but scripts/staging_smoke
.mjs still read .chilly-tabs .is-active and required its
background, and design/visual-baseline.json plus
scripts/factory/visual_gate.py still required tabBg. The
site was right and the smoke mirror was stale again, so a
good deploy read as a failed deploy. DEF-064.
First-pass checklist from Story 93 applied: story ask anchor
names Story 103, Ask Check Decide Save Pick section is plain
markdown with no HTML, old tests checked before the change
(the Story 9 visual gate test asserts baseline version 1 and
tabBg, so both move to version 2 and searchBtnBg in the same
change; no other test asserts the active tab smoke line, and
the Story 102 defect test checks DEF-063 after DEF-062
rather than the register tail, so DEF-064 can follow it),
defect register tail checked (DEF-064 after DEF-063, ids
sorted), no smoke clause is weakened (the computed
ink-colour clause keeps the same exact rgb(16, 20, 24) on
the hero search button the mirror home actually renders,
the mirror block gains a zero home tabs requirement, and
catalogue, search pill, theme and overflow clauses stay),
and no security, consent or dry-run surface changes.
- requires-1: home smoke requires zero home tabs in every
  view (mobile and desktop, light and dark), alongside the
  Story 102 mirror clauses: 1 to 8 popular destinations,
  every name non-empty and unique, Show all destinations to
  /destinations/, no home plan grid, footer last.
- requires-2: the computed-style ink clause moves from the
  removed active tab to the hero search button: smoke reads
  .chilly-search-btn and requires searchBtnBg exactly
  rgb(16, 20, 24) in every view, the same exact colour the
  active tab clause required.
- requires-3: design/visual-baseline.json moves to version
  2 with common searchBtnBg rgb(16, 20, 24) replacing tabBg,
  every view body, card and theme value unchanged, and
  scripts/factory/visual_gate.py compares searchBtnBg so
  the gate after smoke cannot fail on the removed tab.
- ensures-1: every other smoke clause stays as it was:
  catalogue completeness, destinations list at 50 or more
  unique, search pill radius, hero artwork and card radius,
  theme toggle flip and persistence, horizontal overflow,
  noindex, schema, database proof, supplier and checkout
  dry-run markers, dashboard protection and the bounded
  deadline with transient-only retries.
- ensures-2: DEF-064 is recorded in policy/defects.json
  with its clause, test and smoke marker, ids sorted, after
  DEF-063, and the Story 9 visual gate test moves to
  baseline version 2 and searchBtnBg.
- invariants-1: dry-run ON, live parked, test2 only,
  unknown never PASS, no destination or price hardcoded,
  and no smoke or visual clause weakened to make a red
  deploy green.
- failure-1: if home tabs return, the search button
  background changes or disappears, popular destinations
  duplicate or exceed eight, Show all disappears, the full
  list drops below 50 or duplicates a name, a plan grid
  returns home, or a product link renders below the
  footer, smoke fails closed naming the view and values;
  rollback is reverting this story, no data is written.
- forbidden-1: dropping the exact ink-colour computed
  clause instead of moving it, accepting an empty or
  unknown search button background, removing the zero tabs
  check, retrying assertions instead of transient
  failures, and live deploy or merge from this lane.
| requires-1 | test:tests/test_story103_smoke_tab_repair.py::test_zero_home_tabs_mirror_kept |
| requires-2 | test:tests/test_story103_smoke_tab_repair.py::test_search_button_bg_exact_ink |
| requires-3 | test:tests/test_story103_smoke_tab_repair.py::test_visual_baseline_v2_search_btn |
| ensures-1 | test:tests/test_story103_smoke_tab_repair.py::test_other_smoke_clauses_kept |
| ensures-2 | test:tests/test_story103_smoke_tab_repair.py::test_def064_recorded |
| invariants-1 | test:tests/test_story103_smoke_tab_repair.py::test_other_smoke_clauses_kept |
| failure-1 | test:tests/test_story103_smoke_tab_repair.py::test_zero_home_tabs_mirror_kept |
| forbidden-1 | test:tests/test_story103_smoke_tab_repair.py::test_search_button_bg_exact_ink |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 103.
Story ask: does Story 103 repair the staging smoke and
visual gate tab clause so they match the decluttered mirror
home page, at the exact head?
- ASK: each gate names its question, who is asked, Story 103, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-064 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
