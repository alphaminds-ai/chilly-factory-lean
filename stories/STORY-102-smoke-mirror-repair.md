# Story 102 — Smoke mirror repair (DEF-063)
Risk: standard (staging smoke script, story contract, tests and
defect register only; no theme, plugin, endpoint, consent,
secret, money or auth change, dry-run unchanged). Policy
deviation: policy/defects.json gains DEF-063, so the
policy-approved label is required before merge.
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy.
Defect: staging deploy run 51040782852 deployed Story 101 to
test2, then the smoke job failed on desktop-light with
"destination list 8". Story 101 capped home popular
destinations at eight and moved the full list to
/destinations/, but scripts/staging_smoke.mjs still asserted
the old home page: at least 50 destination rows and at least
3 home plan cards. The site was right and the smoke mirror
was stale, so a good deploy read as a failed deploy. DEF-063.
First-pass checklist from Story 93 applied: story ask anchor
names Story 102, Ask Check Decide Save Pick section is plain
markdown with no HTML, old tests checked before the change
(no old test asserts the stale destination-list or plan-card
smoke lines, and the Story 101 defect test checks DEF-062
after DEF-061 rather than the register tail, so DEF-063 can
follow it), defect register tail checked (DEF-063 after
DEF-062, ids sorted), no smoke clause is weakened (the full
list is still required at 50 or more unique destinations,
now fetched from /destinations/ where Story 101 put it, and
the home page gains unique, Show all, no-plan-grid and
footer-last assertions), and no security, consent or dry-run
surface changes.
- requires-1: home smoke requires 1 to 8 popular destinations
  from the live popular block, every name non-empty and
  unique, with a Show all destinations link ending in
  /destinations/, in every view (mobile and desktop, light
  and dark).
- requires-2: smoke fetches /destinations/ once, with the
  same bounded transient retry as the other smoke fetches,
  and requires status 200, the live all-destinations marker,
  at least 50 destinations and every destination name unique.
- requires-3: home smoke requires the footer to end the page:
  a footer exists and no product link renders after it, and
  the home plan grid stays at zero cards as Story 101 left it.
- ensures-1: every other smoke clause stays as it was:
  catalogue completeness, noindex, schema, database proof,
  supplier and checkout dry-run markers, theme toggle,
  overflow, computed styles, dashboard protection and the
  bounded deadline with transient-only retries.
- ensures-2: DEF-063 is recorded in policy/defects.json with
  its clause, test and smoke marker, ids sorted, after
  DEF-062.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, no destination or price hardcoded, and no
  smoke clause weakened to make a red deploy green.
- failure-1: if home popular destinations duplicate or exceed
  eight, Show all disappears, the full list drops below 50 or
  duplicates a name, a plan grid returns home, or a product
  link renders below the footer, smoke fails closed naming
  the view, counts and names; rollback is reverting this
  story, no data is written.
- forbidden-1: lowering the 50-destination floor, accepting
  duplicate names, removing the footer-last or Show all
  checks, retrying assertions instead of transient failures,
  and live deploy or merge from this lane.
| requires-1 | test:tests/test_story102_smoke_mirror_repair.py::test_home_popular_1_to_8_unique_show_all |
| requires-2 | test:tests/test_story102_smoke_mirror_repair.py::test_destinations_fetch_50_unique |
| requires-3 | test:tests/test_story102_smoke_mirror_repair.py::test_footer_last_no_home_plan_grid |
| ensures-1 | test:tests/test_story102_smoke_mirror_repair.py::test_other_smoke_clauses_kept |
| ensures-2 | test:tests/test_story102_smoke_mirror_repair.py::test_def063_recorded |
| invariants-1 | test:tests/test_story102_smoke_mirror_repair.py::test_other_smoke_clauses_kept |
| failure-1 | test:tests/test_story102_smoke_mirror_repair.py::test_destinations_fetch_50_unique |
| forbidden-1 | test:tests/test_story102_smoke_mirror_repair.py::test_home_popular_1_to_8_unique_show_all |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 102.
Story ask: does Story 102 repair the staging smoke mirror so
it matches the Story 101 home page, at the exact head?
- ASK: each gate names its question, who is asked, Story 102, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-063 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
