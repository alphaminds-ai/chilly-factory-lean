# Story 93 — Lean truth repair (DEF-054)
Risk: high
Approval: green auto-approve after CI green plus independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. This lane opens a pull request only: no
merge, no policy label, no deploy, no refactor.
Defect: QA run 51006809865 failed accessibility-89 in all 4
views although the header and footer logo marks render visible
with glyph rgb(16, 20, 24) on background rgb(255, 208, 46).
The two marks carry the identical colour pair, so any reading
that dedupes colour pairs counts one mark and logoMarkVisible
reads false. The clause must count elements, never distinct
colour pairs. The same cycle found metering rows missing for
Stories 86 to 92, the hourly cron body absent from the repo,
and first-pass failures repeating known causes. DEF-054.
- requires-1: QA accessibility-89 counts logo mark elements:
  logoMarkCount equals the number of mark elements found, at
  least 2 are required, and every mark glyph colour differs
  from its own background colour with a non-transparent
  background. Identical header and footer colour pairs count
  as two marks. No dedupe of colour pairs anywhere in the
  clause, and every other accessibility-89 assertion and the
  1000 character detail slice stay unchanged.
- requires-2: metering truth for Stories 86 to 92 is computed
  only from GitHub issue, pull request, merge and verdict
  comment timestamps available through the GitHub command
  line. Lead time is issue to merge, except Story 92 which
  has no issue, so its lead is pull request to merge and is
  labelled that way. First pass means no FAIL verdict, rework
  rounds count distinct heads with a FAIL verdict, and gate
  catches count FAIL verdicts. Tokens unknown and human
  minutes unknown, stated plainly, never invented.
- requires-3: scripts/factory/metering.py derives the same
  rows from a GitHub export JSON input file with no network
  call, naming the lead basis per row and keeping tokens and
  human minutes unknown. metrics.csv gains the seven rows
  for Stories 86 to 92 exactly as computed.
- requires-4: watchdog truth is stated honestly. The policy
  rule in policy/gates.json and scripts/factory/watchdog.py
  carry the DEF-039 start-next-lane rule, verified in repo.
  The hourly cron body in repo: unknown. No cron file or
  cron body text exists in this repository, and workspace
  memory holds no copy of the current hourly body, so this
  story does not claim the cron applied. The exact required
  hourly cron text is recorded below for the coordinator to
  apply and then evidence.
- requires-5: first-pass improvement checklist is written
  into the policy rule and DEF-054: before opening a pull
  request the builder checks the story ask anchor names its
  own story, the ACDSP section is plain naming with no HTML,
  old tests are checked for exact version bump and exact
  defect tail assertions, PHPStan passes on changed PHP, QA
  detail is not truncated for the fields the clause asserts,
  and security checks SSRF, visibility and consent on any
  new endpoint, retrieval or form.
- ensures-1: the plugin split plan below is documentation
  only. No refactor in this story: no plugin file moves, no
  hook changes, no deploy list changes.
- ensures-2: QA clauses other than the logo mark counting
  are unchanged, dry-run stays on, live stays parked, and
  no number in this story is invented: unknown stays unknown.
- invariants-1: dry-run ON, live parked, test2 only, unknown
  never PASS, no secret values in any record, tokens unknown,
  human minutes unknown, no speed claim beyond the measured
  lead times in the table.
- failure-1: if the marks still fail, accessibility-89 fails
  closed with logoMarkCount and both colour pairs in the
  detail; rollback is reverting this story, no data is
  written and no plugin state changes.
- forbidden-1: deduping logo colour pairs, weakening any QA
  assertion, inventing tokens, human minutes, lead times or
  cron evidence, claiming the hourly cron applied without
  evidence, refactoring plugins in this story, and live
  deploy or merge from this lane.
| requires-1 | test:tests/test_story93_lean_truth.py::test_logo_marks_counted_per_element_not_deduped |
| requires-2 | test:tests/test_story93_lean_truth.py::test_metrics_rows_86_to_92_truthful |
| requires-3 | test:tests/test_story93_lean_truth.py::test_metering_from_github_timestamps_only |
| requires-4 | test:tests/test_story93_lean_truth.py::test_watchdog_rule_in_policy_cron_unknown |
| requires-5 | test:tests/test_story93_lean_truth.py::test_first_pass_checklist_in_policy_and_defect |
| ensures-1 | test:tests/test_story93_lean_truth.py::test_plugin_split_plan_no_refactor |
| ensures-2 | test:tests/test_story93_lean_truth.py::test_logo_marks_counted_per_element_not_deduped |
| invariants-1 | test:tests/test_story93_lean_truth.py::test_metrics_rows_86_to_92_truthful |
| failure-1 | test:tests/test_story93_lean_truth.py::test_logo_marks_counted_per_element_not_deduped |
| forbidden-1 | test:tests/test_story93_lean_truth.py::test_watchdog_rule_in_policy_cron_unknown |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown

## Metering Stories 86 to 92 from GitHub timestamps
Source: GitHub command line issue, pull request and verdict
comment records on 2026-12-22. Lead is issue created to pull
request merged, in minutes, except Story 92 which has no
issue and is pull request created to merged. Active minutes
unknown, wait minutes unknown, tokens unknown, human minutes
unknown for every row. Escapes unknown in this table.
Story 86, issue 136, pull request 137, lead 12.43, first
pass yes, rework 0, gate catches 0.
Story 87, issue 138, pull request 139, lead 9.38, first
pass no, rework 1, gate catches 2.
Story 88, issue 140, pull request 141, lead 19.1, first
pass yes, rework 0, gate catches 0.
Story 89, issue 142, pull request 143, lead 19.92, first
pass no, rework 1, gate catches 1.
Story 90, issue 144, pull request 145, lead 7.57, first
pass yes, rework 0, gate catches 0.
Story 91, issue 146, pull request 147, lead 8.72, first
pass yes, rework 0, gate catches 0.
Story 92, no issue, pull request 148, lead 18.1 measured
pull request to merge, first pass no, rework 1, gate
catches 1.
First pass is 4 of 7 stories. That is the whole claim: lead
time and verdict rounds are measured, tokens and human
minutes are unknown, so no cost or speed claim is proven.

## Watchdog and hourly cron truth
Verified in repo: policy/gates.json rule carries Watchdog
DEF-039, idle with ready work must start-next-lane in the
same hourly run through scripts/factory/watchdog.py, idle
with no ready story or unknown state is raise-defect, and
an active lane or open pull request is report-progress.
The hourly cron body in repo: unknown. This repository
holds no cron definition and no copy of the hourly job
text, so whether the running hourly job already carries
the rule is unknown from repo evidence. This story does
not claim the cron applied. Required hourly cron text:
Required hourly cron text: "Lean factory hourly watchdog
and status for alphaminds-ai/chilly-factory-lean. Check
open pull requests, active lanes and ready stories with
the GitHub command line. Apply policy/gates.json Watchdog
DEF-039 through scripts/factory/watchdog.py: idle with
ready work means start-next-lane and start the next story
lane in this same run, never only report idle; idle with
no ready story or unknown state means raise-defect and
pick the next story; an active lane or open pull request
means report-progress with no duplicate lane. Parked
money, live, secrets or big decisions are never
auto-started. Green checks plus reviewer PASS plus
security PASS on the exact head auto-approve, merge and
deploy to test2 only, dry-run on, live parked. Report
story, head, run ids, verdicts, next lane and unknowns
plainly; unknown never PASS."
Applying that text to the running hourly job, and saving
evidence of the applied body, is coordinator work after
this story merges.

## Plugin split plan, documentation only
Today wp-content/plugins holds chilly-chatbot, already
separate since Story 92, plus example-hello-v2 holding
most function in one large plugin, plus example-hello,
the early scaffold. No refactor in this story. The split
runs later, one categorized plugin per story, in this
sequence, each with its own contract and full regression:
Step 0, scaffold removal candidate: example-hello is the
scaffold removal candidate. First evidence which plugins
are active on test2, then remove the scaffold in its own
story only if inactive, with deploy list and QA unchanged.
Step 1, catalogue: supplier catalogue import, destination
search and slugs, plan fine print derivation. Contract
covers published counts, destinations and search clauses;
regression is the full unit suite, PHPStan, catalogue and
search QA in all 4 views, and smoke counts unchanged.
Step 2, account/login: email code login, account pages,
delete account request, rate counters. Contract covers
nonce, capability, consent and rate limit behaviour;
regression adds login and account QA plus security review
of visibility and enumeration surfaces.
Step 3, support: support tickets, support operations
inbox, refund request intake, service banner. Contract
covers private ticket storage and admin only views;
regression adds support QA and the chatbot handoff,
which keeps posting to the same handler name.
Step 4, dashboard/ops: factory dashboard, backup
readiness, legal version line, default content repair.
Contract covers admin only locked answers and honest
unknown states; regression adds dashboard and backup QA.
Step 5, commerce dry-run: checkout dry-run, wallet,
ledger and idempotent orders, split last because it sits
nearest money. Contract covers dry-run honesty, no
payment, no provisioning; regression adds cart and
checkout QA and a security pass on every handler.
Shared pieces, Result and DesignTokens today, move only
when the first split contract names their home, so no
plugin copies shared code. Each split keeps option names,
hook names, shortcode names and table or transient names
unchanged, adds its folder to the staging deploy list in
the same story, activates on test2 only in dependency
order, and rolls back by deactivating the new plugin and
reverting that story. The chatbot plugin chilly-chatbot
stays separate and untouched by every step.

## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 93.
Story ask: does Story 93 repair lean truth, logo counting,
metering, watchdog record, checklist and split plan, at
the exact head?
- ASK: each gate names its question, who is asked, Story 93, head.
- CHECK: CI, reviewer, security, QA and deploy evidence exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-054, metrics rows and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
