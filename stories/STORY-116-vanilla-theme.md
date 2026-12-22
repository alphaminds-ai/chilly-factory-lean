# Story 116 — Vanilla theme from scratch, old theme parked
Risk: high (theme activation, deploy workflow, smoke, plugin
shortcodes). Policy deviation: .github/workflows/staging-deploy.yml
and .github/workflows/ci.yml change, so the coordinator applies
the policy-approved label only after green CI plus independent
reviewer and security PASS on the exact head; the builder never
labels its own pull request, and the labeled CI trigger reruns
CI at that head before merge.
Approval: Sohail directed on 2026-12-22 to park the current theme,
deactivate it on test2, deploy a new vanilla theme from scratch,
and not waste time fixing old theme bugs. Green auto-approve
after CI green plus independent reviewer and security PASS on the
exact head. Dry-run ON, live parked, test2 only. No money, no
secrets.
Backup: tag theme-backup-2026-12-22-pre-rebuild and branch
backup/theme-2026-12-22-pre-rebuild hold the old theme.
Design reference: DESIGN.md, merged on main (pull request 178)
and merged into this branch. This story follows it and carries
no second design system. Repair round: reviewer FAIL comment
7959571834 and security FAIL comment 7959584176 on head c661379
are addressed at the new head and need fresh verdicts.
Ask: does Story 116 activate chilly-vanilla on test2, park
chilly-lean, and render home, destinations and India plans from
published data, on mobile, tablet and desktop, light and dark,
at exact head?
- requires-1: native block theme wp-content/themes/chilly-vanilla
  with theme.json version 3, semantic tokens, templates, parts
  and patterns; raw colours only in theme.json and tokens.css.
- requires-2: plugin activation switches to chilly-vanilla once,
  only on the exact test2 host, only when that theme exists with
  no theme errors, and never undoes a manual rollback on a later
  request; deploy workflow uploads chilly-vanilla and no longer
  uploads chilly-lean; old theme files stay for rollback.
- ensures-1: home shows hero search, at most eight popular
  destinations and Show all; /destinations/ lists every
  destination once with a distinct plan count across same-name
  categories that matches the linked page; India plans show one
  selectable card per published plan with price and details
  inside the same card, truthful All, Unlimited and Fixed
  counts, days selector for one-day plans, travellers selector,
  selected price with breakdown, add to cart, view cart and
  dry-run checkout (disabled); the single product page carries
  the same purchase bar; dry-run cart and checkout panels repeat
  fine print and totals; smoke asserts the chilly-vanilla
  marker, destinations, India cards, purchase hooks, card count
  matching the India page, and single-product purchase hooks;
  CI preview-screenshots artifact carries labelled sample-data
  screenshots and purchase clicks on mobile, tablet and desktop
  in light and dark, linked in the pull request.
- invariants-1: dry-run ON, live parked, test2 only, counts,
  prices and plan types derived from published products, no
  payment or provisioning path added.
- failure-1: missing or errored vanilla theme never switches;
  any non-test2 host never switches; smoke theme, destinations,
  India, purchase or count assertion failure fails the deploy;
  sample-data screenshots never prove the live catalogue.
- forbidden-1: weakening smoke, QA, CI or verdict gates,
  hardcoding destinations, plans or prices, deleting the old
  theme, touching live, money or secrets.
| requires-1 | test:tests/test_story116_vanilla_theme.py::test_vanilla_theme_files_and_tokens |
| requires-2 | test:tests/test_story116_vanilla_theme.py::test_activation_and_deploy_park_old_theme |
| ensures-1 | test:tests/test_story116_vanilla_theme.py::test_home_destinations_india_contract |
| invariants-1 | test:tests/test_story116_vanilla_theme.py::test_activation_and_deploy_park_old_theme |
| failure-1 | test:tests/test_story116_vanilla_theme.py::test_home_destinations_india_contract |
| forbidden-1 | test:tests/test_story116_vanilla_theme.py::test_vanilla_theme_files_and_tokens |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 116.
Story ask: does Story 116 park chilly-lean and activate
chilly-vanilla on test2 with home, destinations and India plans
proven, at exact head?
- ASK: each gate names its question, who is asked, Story 116, head.
- CHECK: CI, reviewer, security, screenshot QA, deploy and smoke evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, screenshots and rollback tag with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
Rollback: revert this pull request or redeploy tag
theme-backup-2026-12-22-pre-rebuild to test2 only, then smoke
must pass again.
