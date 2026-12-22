# Story 82 — Hotspot and dual SIM guide (DEF-043, issue #128)
Risk: standard (read-only guide page, no writes).
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
chilly.red parked, test2 only. Parked decision items excluded.
Audit: Saily coverage items 93 and 94. Only the fine-print
hotspot badge existed; no hotspot guide and no dual-SIM
keep-own-number guide. That gap is DEF-043, after DEF-042.
- requires-1: /hotspot-guide/ serves a guide with first-check
  plan, turn-on sharing, and dual-SIM sections, linked from
  help search topics.
- requires-2: the guide states hotspot depends on plan fine
  print, supplier-silent means unknown and never promised,
  and daily or fair-use limits still apply while sharing.
- ensures-1: dual-SIM steps are general only, home-carrier
  roaming charges are named as unknown to this guide, and no
  carrier, plan, price or network fact is invented.
- ensures-2: QA proves the guide page in mobile/desktop
  light/dark: marker, sections, fine-print honesty, links to
  install and support, no overflow.
- invariants-1: dry-run ON, live parked, test2 only, no
  writes, no money, secrets, payment or provisioning.
- failure-1: any other path returns without output from this
  route. Rollback is reverting this story.
- forbidden-1: promising hotspot on any plan, invented
  charges or settings, weakening any gate.
| requires-1 | test:tests/test_story82_hotspot_dual_sim.py::test_guide_route_and_help_topic |
| requires-2 | test:tests/test_story82_hotspot_dual_sim.py::test_hotspot_depends_on_fine_print |
| ensures-1 | test:tests/test_story82_hotspot_dual_sim.py::test_dual_sim_general_no_invented_facts |
| ensures-2 | test:tests/test_story82_hotspot_dual_sim.py::test_qa_hotspot_guide_clause |
| invariants-1 | test:tests/test_story82_hotspot_dual_sim.py::test_no_writes |
| failure-1 | test:tests/test_story82_hotspot_dual_sim.py::test_guide_route_and_help_topic |
| forbidden-1 | test:tests/test_story82_hotspot_dual_sim.py::test_hotspot_depends_on_fine_print |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 82.
Story ask: does Story 82 give an honest hotspot and dual-SIM
guide on test2, at the exact head?
- ASK: each gate names its question, who is asked, Story 82, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-043 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
