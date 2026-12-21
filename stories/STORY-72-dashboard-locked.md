# Story 72 — Factory dashboard anonymous locked page (issue #107)
Risk: high
Approval: builder does not merge or apply the policy label; green
auto-approve stays with the coordinator lane after independent
reviewer and security PASS on the exact head. Dry-run ON, live
parked, test2 only. Parked decisions excluded. Audit main
d44ffea: QA run 50876350380 TOTAL 284 PASS 276 FAIL 8, every
failure factory-dashboard 404 console-errors plus
failed-requests in desktop-light, desktop-dark, mobile-light
and mobile-dark; catalogue-complete passes, deploy and smoke
pass. Audit result: the page exists, private, shortcode
present (home marker ready, Story 58 deploy-ensure), so it is
not missing, trashed or wrong visibility; private is by design
(Story 24). WordPress returns 404 for a private page to
anonymous and non-admin visitors before the shortcode runs, so
the existing locked message in FactoryDashboard.php never
renders for them. Smoke only asserted no pipeline-data leak
and logged the status, so 404 passed smoke; QA gates-acdsp
passed on login text in the 404 template while console-errors
and failed-requests truthfully failed. DEF-032 records this
defect after DEF-031.
- requires-1: the exact private shortcode dashboard page stays private and ready on test2; the home marker and deploy-ensure keep proving that state truthfully and fail on missing or invalid.
- ensures-1: when an anonymous or non-admin visitor sends GET or HEAD to the exact /factory-dashboard/ path on test2 and the page state is ready, the system returns 200 with a locked/login page carrying data-factory-dashboard locked and a login link, with no pipeline, snapshot or gates data and no external assets, so no console or failed-request error occurs in any of the 4 QA views.
- ensures-2: when an admin with manage_options requests the dashboard, it renders as today through the private page and shortcode, with no locked-page interception.
- ensures-3: if the page is missing, invalid or occupied (DEF-021), the host is not test2, the path is not exact, or the method is not GET or HEAD, there is no interception and WordPress answers truthfully, including 404; smoke asserts anonymous status 200 plus locked plus login, QA gates-acdsp asserts status 200 plus locked plus login in all 4 views, and console-errors and failed-requests assertions stay unchanged in strength with no whitelist.
- invariants-1: test2 only, dry-run ON, live parked, page never made public, unknown never PASS, no secret values in code, logs or records, skipped deploy is not Done.
- failure-1: a missing or invalid page still fails the marker, smoke and QA by name instead of serving a fake locked page; rollback is reverting this pull request and redeploying previous main, then smoke and QA must pass again apart from the known DEF-032 404.
- forbidden-1: making the dashboard page public, leaking pipeline, snapshot or gates data to anonymous or non-admin visitors, weakening or whitelisting smoke or QA console-errors or failed-requests, intercepting other paths, hosts or methods, live changes, builder self-labelling or merging.
| requires-1 | test:tests/test_story72_dashboard_locked.py::test_locked_decision_matrix |
| ensures-1 | test:tests/test_story72_dashboard_locked.py::test_locked_decision_matrix |
| ensures-2 | test:tests/test_story72_dashboard_locked.py::test_locked_html_no_data_no_assets |
| ensures-3 | test:tests/test_story72_dashboard_locked.py::test_smoke_qa_assert_200_locked_no_whitelist |
| invariants-1 | test:tests/test_story72_dashboard_locked.py::test_contract_acdsp_and_def032 |
| failure-1 | test:tests/test_story72_dashboard_locked.py::test_locked_decision_matrix |
| forbidden-1 | test:tests/test_story72_dashboard_locked.py::test_smoke_qa_assert_200_locked_no_whitelist |
rework_rounds: unknown
escaped_defects: unknown
lead_time: unknown
tokens: unknown
## Ask Check Decide Save Pick
Gates: policy/gates.json, all 12 gates apply to Story 72.
Story ask: does Story 72 make the private factory dashboard answer anonymous and non-admin visitors on test2 with a truthful 200 locked/login page and no data leak, while missing or invalid stays a truthful failure, at the exact head?
- ASK: each gate names its question, who is asked, Story 72, head.
- CHECK: CI, reviewer, security, deploy, smoke and QA run evidence at the exact head; unknown stays unknown, stale head does not count.
- DECIDE: PASS, FAIL-repair, PARK-decision or DISCARD-rewrite by policy/gates.json decide rules, green auto-approve unchanged.
- SAVE: pull request verdicts, run ids, DEF-032 and dashboard snapshot with ids or links, no secret values.
- PICK: merge and deploy, repair lane, next story, park or discard, named owner or lane, no idle blocked work.
QA clause: gates-acdsp in all 4 views requires status 200, locked marker and login link with no gates panel or pipeline text; console-errors and failed-requests stay zero with no whitelist.
